<?php

namespace FluentCartMigrator\Classes\EDD3;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\ProductDetail;
use FluentCartMigrator\Classes\Dto\ReviewData;
use FluentCartMigrator\Classes\Load\ReviewWriter;
use FluentCartMigrator\Classes\Support\MigrationLog;

/**
 * Reads EDD Reviews (2.x) out of wp_comments and hands them to ReviewWriter.
 *
 * EDD Reviews stores a review and its replies as comments of type
 * 'edd_review' on a `download` post. Rating and title live in comment meta
 * (`edd_rating`, `edd_review_title`); moderation lives in `edd_review_approved`
 * (1 / 0 / spam / trash), and the add-on shows a review only when that meta
 * and comment_approved are both 1. It stores no verified-purchase flag: it
 * checks the reviewer's purchases at render time, so this does the same
 * against the migrated orders.
 *
 * Paging is a monotonic comment_ID cursor, so a reply is always reached after
 * its parent. The add-on hides its reviews from WP_Comment_Query
 * (`pre_get_comments`), so everything here reads with SQL.
 */
class ReviewMigrator
{
    /**
     * comment_meta key on the EDD comment holding the migrated fct review id.
     */
    const EDD_TO_REVIEW_META = '_fct_migrated_edd_review_id';

    /** Post meta on the EDD download holding the migrated FluentCart product id. */
    const DOWNLOAD_PRODUCT_META = '_fcart_migrated_id';

    const SOURCE = 'edd';

    const REVIEW_TYPE = 'edd_review';

    /** EDD order statuses that count as a purchase. */
    const PAID_STATUSES = ['complete', 'partially_refunded', 'processing', 'edd_subscription', 'publish'];

    /** @var array<int,int> user id => is-staff (per batch) */
    protected $staffCache = [];

    /** @var array<string,int|null> lowercased email => fct customer id (per batch) */
    protected $customerCache = [];

    /** @var bool */
    protected $allowMultipleReplies;

    public function __construct()
    {
        $this->allowMultipleReplies = self::multipleRepliesAllowed();
    }

    public static function multipleRepliesAllowed()
    {
        if (!class_exists('\FluentCart\App\Services\ProductReviewService')) {
            return false;
        }

        return (bool) \FluentCart\App\Services\ProductReviewService::isMultipleRepliesAllowed();
    }

    /**
     * Reviews written before EDD Reviews 2.0 are plain comments with an
     * `edd_review_title` meta. The add-on's upgrade routine converts them and
     * uses this same query to decide whether it still needs to run.
     */
    public static function hasLegacyReviews()
    {
        global $wpdb;

        return (bool) $wpdb->get_var(
            "SELECT c.comment_ID
             FROM {$wpdb->commentmeta} cm
             INNER JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
             WHERE cm.meta_key = 'edd_review_title'
               AND c.comment_type <> '" . self::REVIEW_TYPE . "'
             LIMIT 1"
        );
    }

    /* -----------------------------------------------------------------
     | Counts (stats screen)
     * ----------------------------------------------------------------- */

    public static function countReviews()
    {
        return self::countByDepth('top');
    }

    public static function countReplies()
    {
        return self::countByDepth('replies');
    }

    protected static function countByDepth($which)
    {
        global $wpdb;

        $parent = $which === 'replies' ? '>' : '=';

        return (int) $wpdb->get_var(
            "SELECT COUNT(*)
             FROM {$wpdb->comments} c
             INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
             WHERE p.post_type = 'download'
               AND c.comment_type = '" . self::REVIEW_TYPE . "'
               AND c.comment_parent {$parent} 0"
        );
    }

    /**
     * Replies left behind when multiple replies are off: every reply except
     * the first on each review.
     */
    public static function countDroppedReplies()
    {
        global $wpdb;

        $type = self::REVIEW_TYPE;

        $kept = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT r.comment_parent)
             FROM {$wpdb->comments} r
             INNER JOIN {$wpdb->comments} t ON t.comment_ID = r.comment_parent AND t.comment_parent = 0
             INNER JOIN {$wpdb->posts} p ON p.ID = r.comment_post_ID
             WHERE p.post_type = 'download'
               AND r.comment_type = '{$type}'
               AND t.comment_type = '{$type}'"
        );

        return max(0, self::countReplies() - $kept);
    }

    public static function hasCommentsAfter($afterId)
    {
        global $wpdb;

        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT c.comment_ID
             FROM {$wpdb->comments} c
             INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
             WHERE p.post_type = 'download'
               AND c.comment_type = %s
               AND c.comment_ID > %d
             LIMIT 1",
            self::REVIEW_TYPE,
            (int) $afterId
        ));
    }

    /* -----------------------------------------------------------------
     | One page
     * ----------------------------------------------------------------- */

    /**
     * @return array{processed:int,has_more:bool,last_id:int,migrated_ids:int[],errors:array}
     */
    public function migratePage($afterId, $perPage = 200)
    {
        global $wpdb;

        $comments = $wpdb->get_results($wpdb->prepare(
            "SELECT c.comment_ID, c.comment_post_ID, c.comment_parent, c.comment_author,
                    c.comment_author_email, c.comment_author_IP, c.comment_date, c.comment_date_gmt,
                    c.comment_content, c.comment_approved, c.user_id
             FROM {$wpdb->comments} c
             INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID
             WHERE p.post_type = 'download'
               AND c.comment_type = %s
               AND c.comment_ID > %d
             ORDER BY c.comment_ID ASC
             LIMIT %d",
            self::REVIEW_TYPE,
            (int) $afterId,
            (int) $perPage
        ));

        $result = [
            'processed'    => 0,
            'has_more'     => false,
            'last_id'      => (int) $afterId,
            'migrated_ids' => [],
            'errors'       => [],
        ];

        if (!$comments) {
            return $result;
        }

        $commentIds = wp_list_pluck($comments, 'comment_ID');
        $meta = $this->loadMeta($commentIds);

        update_meta_cache('comment', $commentIds);

        // One page commits or rolls back as a whole, mapping meta included.
        $wpdb->query('START TRANSACTION');

        try {
            foreach ($comments as $comment) {
                $result['last_id'] = (int) $comment->comment_ID;

                $outcome = $this->migrateComment($comment, $meta);
                if ($outcome === true || $outcome === 'existing') {
                    if ($outcome === true) {
                        $result['processed']++;
                    }
                    $result['migrated_ids'][] = (int) $comment->comment_ID;
                } elseif (is_array($outcome)) {
                    $result['errors'][] = $outcome;
                }
            }
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }

        $wpdb->query('COMMIT');

        $result['has_more'] = count($comments) >= (int) $perPage;

        return $result;
    }

    /**
     * @return true|string|array true inserted, 'existing' already imported, array skip/failure descriptor
     */
    protected function migrateComment($comment, array $meta)
    {
        $commentId = (int) $comment->comment_ID;

        if (ReviewWriter::existingRow($commentId, self::EDD_TO_REVIEW_META)) {
            return 'existing';
        }

        $content = trim((string) $comment->comment_content);
        $isReply = ((int) $comment->comment_parent) > 0;
        $rating  = $isReply ? 0 : (int) ($meta[$commentId]['edd_rating'] ?? 0);
        $title   = $isReply ? '' : wp_specialchars_decode(trim((string) ($meta[$commentId]['edd_review_title'] ?? '')), ENT_QUOTES);

        $postId = $this->fctProductId((int) $comment->comment_post_ID);
        if (!$postId) {
            return $this->skip($commentId, 'edd_review_product_not_migrated', $comment);
        }

        if ($content === '' && !$rating) {
            return $this->skip($commentId, 'edd_review_empty_content', $comment);
        }

        if ($isReply && !$this->allowMultipleReplies) {
            $rootId = ReviewWriter::rootReviewId((int) $comment->comment_parent, self::EDD_TO_REVIEW_META);

            if (!$rootId) {
                $rootId = ReviewWriter::rootReviewId($this->sourceRootId((int) $comment->comment_parent), self::EDD_TO_REVIEW_META);
            }

            if ($rootId && ReviewWriter::hasReply($rootId)) {
                return $this->skip($commentId, 'edd_review_extra_reply', $comment);
            }
        }

        // EDD Reviews stores no `edd_review_approved` on replies; they follow comment_approved.
        $eddApproved = $meta[$commentId]['edd_review_approved'] ?? ($isReply ? '1' : null);

        $createdAt = self::createdAt($comment);
        $userId    = (int) $comment->user_id;
        $order     = $isReply ? null : $this->purchaseOrder($userId, (int) $comment->comment_post_ID, $createdAt);

        $customerId = $order && $order->customer_id ? (int) $order->customer_id : null;
        if (!$customerId) {
            $customerId = $this->fctCustomerId((string) $comment->comment_author_email);
        }

        $data = ReviewData::make([
            'sourceId'       => $commentId,
            'parentSourceId' => (int) $comment->comment_parent,
            'postId'         => $postId,
            'reviewerName'   => (string) $comment->comment_author,
            'reviewerEmail'  => (string) $comment->comment_author_email,
            'title'          => $title !== '' ? $title : null,
            'content'        => $content,
            'rating'         => $isReply ? null : $rating,
            'status'         => self::status($eddApproved, $comment->comment_approved),
            'isVerified'     => $order ? 1 : 0,
            'isAdminReply'   => $isReply ? $this->isStaff($userId) : 0,
            'userId'         => $userId ?: null,
            'customerId'     => $customerId,
            'orderId'        => $order ? (int) $order->id : null,
            'ipAddress'      => (string) $comment->comment_author_IP,
            'media'          => [],
            'createdAt'      => $createdAt,
            'source'         => self::SOURCE,
            'mappingKeys'    => ['source' => self::EDD_TO_REVIEW_META],
        ]);

        $written = ReviewWriter::write($data);

        if (is_wp_error($written)) {
            $code = $written->get_error_code() === 'review_orphan_parent'
                ? 'edd_review_orphan_parent'
                : 'edd_review_write_failed';

            return $this->skip($commentId, $code, $comment, $written->get_error_message());
        }

        return true;
    }

    /* -----------------------------------------------------------------
     | Mapping helpers
     * ----------------------------------------------------------------- */

    protected function sourceRootId($commentId)
    {
        for ($hops = 0; $commentId && $hops < 50; $hops++) {
            $source = get_comment($commentId);
            if (!$source || !(int) $source->comment_parent) {
                break;
            }
            $commentId = (int) $source->comment_parent;
        }

        return (int) $commentId;
    }

    protected static function createdAt($comment)
    {
        $gmt = (string) $comment->comment_date_gmt;
        if ($gmt !== '' && strpos($gmt, '0000-00-00') !== 0) {
            return $gmt;
        }

        $local = (string) ($comment->comment_date ?? '');
        if ($local !== '' && strpos($local, '0000-00-00') !== 0) {
            return get_gmt_from_date($local);
        }

        return '';
    }

    /**
     * EDD Reviews moderates through `edd_review_approved` and leaves
     * comment_approved at 1, so the meta decides; WordPress's own spam/trash
     * still wins. Missing or unknown meta is pending, as in the add-on.
     */
    public static function status($eddApproved, $commentApproved)
    {
        $eddApproved     = (string) $eddApproved;
        $commentApproved = (string) $commentApproved;

        if ($eddApproved === 'spam' || $commentApproved === 'spam') {
            return 'spam';
        }

        if ($eddApproved === 'trash' || in_array($commentApproved, ['trash', 'post-trashed'], true)) {
            return 'trash';
        }

        if ($eddApproved === '1' && in_array($commentApproved, ['1', 'approve'], true)) {
            return 'approved';
        }

        return 'pending';
    }

    protected function fctProductId($downloadId)
    {
        if (!$downloadId) {
            return 0;
        }

        return (int) get_post_meta($downloadId, self::DOWNLOAD_PRODUCT_META, true);
    }

    /**
     * The reviewer's latest paid EDD order for this download, dated on or
     * before the review, that was migrated (EDD 3 orders keep their id in
     * FluentCart). Matches on user_id only, like the add-on's own check;
     * guests are never verified.
     *
     * @return Order|null
     */
    protected function purchaseOrder($userId, $downloadId, $createdAt)
    {
        global $wpdb;

        if (!$userId || !$downloadId) {
            return null;
        }

        $statuses = implode(',', array_map(function ($status) {
            return "'" . esc_sql($status) . "'";
        }, self::PAID_STATUSES));

        $dateClause = '';
        $args       = [$downloadId, $userId];
        if ($createdAt !== '') {
            $dateClause = 'AND o.date_created <= %s';
            $args[]     = $createdAt;
        }

        $eddOrderIds = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT o.id
             FROM {$wpdb->prefix}edd_order_items oi
             INNER JOIN {$wpdb->prefix}edd_orders o ON o.id = oi.order_id
             WHERE oi.product_id = %d
               AND o.user_id = %d
               AND o.type = 'sale'
               AND o.status IN ({$statuses})
               {$dateClause}
             ORDER BY o.date_created DESC, o.id DESC
             LIMIT 50",
            $args
        )));

        if (!$eddOrderIds) {
            return null;
        }

        $migrated = Order::query()->whereIn('id', $eddOrderIds)->get(['id', 'customer_id'])->keyBy('id');

        foreach ($eddOrderIds as $orderId) {
            if (isset($migrated[$orderId])) {
                return $migrated[$orderId];
            }
        }

        return null;
    }

    /**
     * Existing FluentCart customer for this email, or null. Never creates one.
     */
    protected function fctCustomerId($email)
    {
        $email = trim($email);
        if (!$email) {
            return null;
        }

        $key = strtolower($email);
        if (array_key_exists($key, $this->customerCache)) {
            return $this->customerCache[$key];
        }

        $customer = Customer::query()->where('email', $email)->first();

        $this->customerCache[$key] = $customer ? (int) $customer->id : null;

        return $this->customerCache[$key];
    }

    protected function isStaff($userId)
    {
        if (!$userId) {
            return 0;
        }

        if (isset($this->staffCache[$userId])) {
            return $this->staffCache[$userId];
        }

        $isStaff = user_can($userId, 'manage_shop_settings') || user_can($userId, 'moderate_comments');

        $this->staffCache[$userId] = $isStaff ? 1 : 0;

        return $this->staffCache[$userId];
    }

    /**
     * Turn reviews off on every migrated product whose EDD reviews are closed
     * or disabled (`edd_reviews_status`). Re-running it changes nothing.
     *
     * @return int products updated
     */
    public static function syncClosedProductReviews()
    {
        global $wpdb;

        $productIds = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT CAST(pm.meta_value AS UNSIGNED)
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             INNER JOIN {$wpdb->postmeta} st ON st.post_id = p.ID AND st.meta_key = 'edd_reviews_status'
             WHERE pm.meta_key = %s
               AND p.post_type = 'download'
               AND st.meta_value IN ('closed', 'disabled')",
            self::DOWNLOAD_PRODUCT_META
        )));

        $productIds = array_values(array_filter($productIds));
        if (!$productIds) {
            return 0;
        }

        $updated = 0;
        foreach (array_chunk($productIds, 200) as $chunk) {
            $details = ProductDetail::query()->whereIn('post_id', $chunk)->get();
            foreach ($details as $detail) {
                $otherInfo = $detail->other_info;
                if (!is_array($otherInfo)) {
                    $otherInfo = [];
                }
                if (($otherInfo['reviews_enabled'] ?? '') === 'no') {
                    continue;
                }
                $otherInfo['reviews_enabled'] = 'no';
                $detail->other_info = $otherInfo;
                $detail->save();
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * @return array<int,array<string,string>>
     */
    protected function loadMeta(array $commentIds)
    {
        global $wpdb;

        $commentIds = array_map('intval', array_filter($commentIds));
        if (!$commentIds) {
            return [];
        }

        $ids  = implode(',', $commentIds);
        $rows = $wpdb->get_results(
            "SELECT comment_id, meta_key, meta_value
             FROM {$wpdb->commentmeta}
             WHERE comment_id IN ({$ids})
               AND meta_key IN ('edd_rating', 'edd_review_title', 'edd_review_approved')
             ORDER BY meta_id ASC"
        );

        $meta = [];
        foreach ($rows as $row) {
            $meta[(int) $row->comment_id][$row->meta_key] = $row->meta_value;
        }

        return $meta;
    }

    protected function skip($commentId, $code, $comment, $message = '')
    {
        $reason = MigrationLog::reason($code);

        return [
            'id'      => $commentId,
            'code'    => $code,
            'message' => $message ?: $reason['title'],
            'context' => [
                'product_id' => (int) $comment->comment_post_ID,
                'author'     => (string) $comment->comment_author,
                'name'       => (string) $comment->comment_author,
                'email'      => (string) $comment->comment_author_email,
                'date'       => self::createdAt($comment),
                'url'        => get_edit_comment_link($commentId) ?: '',
            ],
        ];
    }
}
