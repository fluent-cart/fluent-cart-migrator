<?php

namespace FluentCartMigrator\Classes;

use FluentCart\Api\StoreSettings;
use FluentCart\App\App;
use FluentCart\App\Models\AppliedCoupon;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\Database\DBMigrator;
use FluentCartMigrator\Classes\Contracts\SourceMigratorInterface;
use FluentCartMigrator\Classes\EDD3\ReviewMigrator;
use FluentCartMigrator\Classes\Load\ReviewWriter;
use FluentCartMigrator\Classes\Support\BatchRuntime;
use FluentCartMigrator\Classes\Support\MigrationLog;
use FluentCartMigrator\Classes\Support\TaxonomyApplier;
use FluentCartMigrator\Classes\Support\TaxonomyMap;
use FluentCartMigrator\Classes\Edd3\MigratorCli;
use FluentCartMigrator\Classes\Edd3\MigratorHelper;

/**
 * EDD migration source. Implements SourceMigratorInterface so it can be resolved
 * generically by SourceManager alongside other sources (WooCommerce, SureCart).
 */
class MigratorService implements SourceMigratorInterface
{
    /**
     * EDD migration progress option key.
     */
    const STATE_OPTION = '__fluent_cart_edd3_migration_steps';

    /**
     * EDD failed-payment log option key.
     */
    const FAILED_LOG_OPTION = '_fluent_edd_failed_payment_logs';

    public function key()
    {
        return 'edd';
    }

    public function detect()
    {
        global $wpdb;

        $eddActive   = class_exists('Easy_Digital_Downloads') || defined('EDD_VERSION');
        $hasV3Tables = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}edd_orders'") !== null;
        $version     = defined('EDD_VERSION') ? EDD_VERSION : null;

        if ($hasV3Tables && $version) {
            $compatibility = [
                'state'   => 'pass',
                /* translators: %s: EDD version number */
                'title'   => sprintf(__('EDD 3.x detected (v%s)', 'fluent-cart-migrator'), $version),
                'message' => __('Your Easy Digital Downloads installation is compatible with the migration tool.', 'fluent-cart-migrator'),
            ];
        } elseif ($hasV3Tables) {
            $compatibility = [
                'state'   => 'data_only',
                'title'   => __('EDD data found', 'fluent-cart-migrator'),
                'message' => __('EDD is not currently active, but migration data (v3 tables) was detected. You can proceed.', 'fluent-cart-migrator'),
            ];
        } else {
            $compatibility = [
                'state'   => 'blocked',
                /* translators: %s: EDD version number */
                'title'   => sprintf(__('EDD %s detected', 'fluent-cart-migrator'), $version ?: __('(unknown version)', 'fluent-cart-migrator')),
                'message' => __('Migration requires EDD 3.0 or later. Please upgrade EDD first, then return here.', 'fluent-cart-migrator'),
            ];
        }

        return [
            'key'           => 'edd',
            'name'          => 'Easy Digital Downloads',
            'detected'      => $eddActive || $hasV3Tables,
            'version'       => $version,
            'has_v3_tables' => $hasV3Tables,
            'compatibility' => $compatibility,
        ];
    }

    /**
     * Interface alias for the EDD stats payload.
     */
    public function getStats()
    {
        return $this->getEddStats();
    }

    /**
     * Page the payments step should resume from, derived from saved EDD state.
     */
    public function getPaymentResumePage()
    {
        $migrationSteps = get_option(self::STATE_OPTION, []);
        $page = 1;

        if (is_array($migrationSteps) && !empty($migrationSteps['last_order_page'])) {
            $page = (int) $migrationSteps['last_order_page'];
            // If resuming an unfinished run, start from the next page.
            if ($page > 1 && ($migrationSteps['payments'] ?? '') !== 'yes') {
                $page++;
            }
        }

        return $page;
    }

    /**
     * Migrate EDD Reviews in two resumable phases, as the WooCommerce source:
     * `import` walks wp_comments by a comment_ID cursor, `aggregate` rebuilds
     * the rating summary of every product that gained reviews.
     */
    public function migrateReviews($perPage = 200, $maxSeconds = 25)
    {
        // Blocks this step only; products, orders and the rest still migrate.
        $unavailable = $this->reviewsUnavailableError();
        if ($unavailable) {
            return $unavailable;
        }

        if ($this->isReviewsStepDone() && !$this->reopenReviewsForNewComments()) {
            $reviewLog = $this->reviewLogPayload();

            return [
                'success'         => true,
                'step'            => 'reviews',
                'phase'           => 'done',
                'processed'       => 0,
                'has_more'        => false,
                'skipped_replies' => $reviewLog['skipped_replies'],
                'errors_in_batch' => $reviewLog['errors_in_batch'],
                'log_counts'      => $reviewLog['log_counts'],
                'skipped'         => true,
                'migration_state' => $this->getMigrationState(),
            ];
        }

        $state = $this->getMigrationState();
        $phase = ($state['review_phase'] ?? 'import') === 'aggregate' ? 'aggregate' : 'import';

        if ($phase === 'import') {
            return $this->importReviews($perPage, $maxSeconds);
        }

        return $this->aggregateReviewRatings($maxSeconds);
    }

    public function getReviewAvailability()
    {
        $error = $this->reviewsUnavailableError();

        $reason = ReviewWriter::unavailableReason();
        if (!$reason && $error) {
            $reason = $error->get_error_code();
        }

        return [
            'available' => !$error,
            'reason'    => $reason,
            'message'   => $error ? $error->get_error_message() : '',
        ];
    }

    /**
     * @return \WP_Error|null
     */
    private function reviewsUnavailableError()
    {
        $error = ReviewWriter::unavailableError();
        if ($error) {
            return $error;
        }

        // No partial import: old-format reviews are invisible to the reader,
        // so importing the rest would silently lose them.
        if (ReviewMigrator::hasLegacyReviews()) {
            return new \WP_Error(
                'edd_reviews_legacy_format',
                __('Reviews use the old EDD Reviews format. Run the EDD Reviews database upgrade to migrate them.', 'fluent-cart-migrator')
            );
        }

        return null;
    }

    private function getMigrationState()
    {
        $state = get_option(self::STATE_OPTION, []);

        return is_array($state) ? $state : [];
    }

    private function saveMigrationState(array $state)
    {
        update_option(self::STATE_OPTION, $state);
    }

    private function isReviewsStepDone()
    {
        return ($this->getMigrationState()['reviews'] ?? '') === 'yes';
    }

    private function reopenReviewsForNewComments()
    {
        $cursor = $this->reviewsResumeCursor();
        if ($cursor === null) {
            return false;
        }

        $state = $this->getMigrationState();
        unset($state['reviews']);
        $state['review_phase']   = 'import';
        $state['last_review_id'] = $cursor;
        $this->saveMigrationState($state);

        return true;
    }

    /**
     * Where a finished reviews step should resume, or null when nothing is
     * waiting. Reviews skipped because their download was not migrated sit
     * behind the cursor, so once it is mapped the cursor rewinds to them.
     */
    private function reviewsResumeCursor()
    {
        global $wpdb;

        $cursor = (int) ($this->getMigrationState()['last_review_id'] ?? 0);

        $waitingIds = [];
        foreach ($this->reviewLogEntries() as $entry) {
            if ($entry['code'] === 'edd_review_product_not_migrated') {
                $waitingIds[] = (int) $entry['id'];
            }
        }

        $retryFrom = 0;
        foreach (array_chunk(array_filter($waitingIds), 1000) as $chunk) {
            $first = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT MIN(c.comment_ID)
                 FROM {$wpdb->comments} c
                 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = c.comment_post_ID AND pm.meta_key = %s AND CAST(pm.meta_value AS UNSIGNED) > 0
                 WHERE c.comment_ID IN (" . implode(',', $chunk) . ")",
                ReviewMigrator::DOWNLOAD_PRODUCT_META
            ));
            if ($first && (!$retryFrom || $first < $retryFrom)) {
                $retryFrom = $first;
            }
        }

        if ($retryFrom && $retryFrom <= $cursor) {
            return $retryFrom - 1;
        }

        return ReviewMigrator::hasCommentsAfter($cursor) ? $cursor : null;
    }

    private function logEntries()
    {
        return MigrationLog::entries(MigrationLog::all(self::FAILED_LOG_OPTION));
    }

    private function reviewLogEntries()
    {
        return array_values(array_filter($this->logEntries(), function ($entry) {
            return $entry['type'] === 'review';
        }));
    }

    /**
     * Order failures only; review skips have their own row.
     */
    private function orderLogCount()
    {
        return count(array_filter($this->logEntries(), function ($entry) {
            return $entry['type'] !== 'review';
        }));
    }

    private function skippedRepliesCount(array $reviewEntries)
    {
        return count(array_filter($reviewEntries, function ($entry) {
            return $entry['code'] === 'edd_review_extra_reply';
        }));
    }

    private function reviewLogPayload()
    {
        $entries = $this->reviewLogEntries();

        return [
            'skipped_replies' => $this->skippedRepliesCount($entries),
            'errors_in_batch' => count($entries),
            'log_counts'      => MigrationLog::counts($entries),
        ];
    }

    private function migratedReviewsCount()
    {
        global $wpdb;

        if (!ReviewWriter::isAvailable()) {
            return 0;
        }

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*)
             FROM {$wpdb->commentmeta} cm
             INNER JOIN {$wpdb->prefix}fct_product_reviews r ON r.id = CAST(cm.meta_value AS UNSIGNED)
             WHERE cm.meta_key = %s",
            ReviewMigrator::EDD_TO_REVIEW_META
        ));
    }

    private function importReviews($perPage, $maxSeconds)
    {
        $migrator  = new ReviewMigrator();
        $startedAt = time();
        $processed = 0;
        $hasMore   = true;

        $lastId = (int) ($this->getMigrationState()['last_review_id'] ?? 0);

        while ($hasMore) {
            $batch = $migrator->migratePage($lastId, $perPage);

            $processed += (int) $batch['processed'];
            $lastId     = (int) $batch['last_id'];
            $hasMore    = !empty($batch['has_more']);

            foreach ($batch['errors'] as $error) {
                MigrationLog::record(self::FAILED_LOG_OPTION, MigrationLog::key('review', $error['id']), [
                    'type'    => 'review',
                    'id'      => $error['id'],
                    'code'    => $error['code'],
                    'stage'   => 'reviews',
                    'message' => $error['message'],
                    'context' => $error['context'],
                ]);

                if (defined('WP_CLI') && WP_CLI) {
                    \WP_CLI::line(MigrationLog::key('review', $error['id']) . ' => ' . $error['message']);
                }
            }

            // A review that imports on a retry is no longer a skip.
            if ($batch['migrated_ids']) {
                MigrationLog::forget(self::FAILED_LOG_OPTION, array_map(function ($id) {
                    return MigrationLog::key('review', $id);
                }, $batch['migrated_ids']));
            }

            $state                   = $this->getMigrationState();
            $state['last_review_id'] = $lastId;
            $this->saveMigrationState($state);

            BatchRuntime::freeMemory();

            if (!$hasMore) {
                break;
            }

            if ($maxSeconds > 0 && (time() - $startedAt) >= $maxSeconds) {
                break;
            }

            if (BatchRuntime::memoryNearLimit()) {
                break;
            }
        }

        if (!$hasMore) {
            ReviewMigrator::syncClosedProductReviews();

            $state                           = $this->getMigrationState();
            $state['review_phase']           = 'aggregate';
            $state['last_aggregate_post_id'] = 0;
            $this->saveMigrationState($state);
            $hasMore = true;
        }

        $reviewLog = $this->reviewLogPayload();

        return [
            'success'         => true,
            'step'            => 'reviews',
            'phase'           => 'import',
            'processed'       => $processed,
            'skipped_replies' => $reviewLog['skipped_replies'],
            'has_more'        => $hasMore,
            'errors_in_batch' => $reviewLog['errors_in_batch'],
            'log_counts'      => $reviewLog['log_counts'],
            'migration_state' => $this->getMigrationState(),
        ];
    }

    private function aggregateReviewRatings($maxSeconds)
    {
        $startedAt = time();
        $processed = 0;
        $hasMore   = true;

        $lastId = (int) ($this->getMigrationState()['last_aggregate_post_id'] ?? 0);

        while ($hasMore) {
            $productIds = ReviewWriter::productIdsAfter($lastId, 200);

            if (!$productIds) {
                $hasMore = false;
                break;
            }

            \FluentCart\Api\Resource\ProductReviewResource::recalculateProductRatings($productIds);

            $processed += count($productIds);
            $lastId     = (int) end($productIds);

            $state                           = $this->getMigrationState();
            $state['last_aggregate_post_id'] = $lastId;
            $this->saveMigrationState($state);

            BatchRuntime::freeMemory();

            if ($maxSeconds > 0 && (time() - $startedAt) >= $maxSeconds) {
                break;
            }

            if (BatchRuntime::memoryNearLimit()) {
                break;
            }
        }

        if (!$hasMore) {
            $state            = $this->getMigrationState();
            $state['reviews'] = 'yes';
            $this->saveMigrationState($state);
            $this->buildAndSaveSummary();
        }

        $reviewLog = $this->reviewLogPayload();

        return [
            'success'         => true,
            'step'            => 'reviews',
            'phase'           => 'aggregate',
            'processed'       => $processed,
            'skipped_replies' => $reviewLog['skipped_replies'],
            'has_more'        => $hasMore,
            'errors_in_batch' => $reviewLog['errors_in_batch'],
            'log_counts'      => $reviewLog['log_counts'],
            'migration_state' => $this->getMigrationState(),
        ];
    }

    public function getRecountSubsteps()
    {
        return ['fix_reactivations', 'fix_subs_uuid', 'coupons', 'customers', 'subscriptions'];
    }

    /**
     * Interface alias for resetMigration().
     */
    public function reset()
    {
        return $this->resetMigration();
    }

    private function loadEddClasses()
    {
        require_once FLUENTCART_MIGRATOR_PLUGIN_PATH . 'Classes/EDD3/MigratorCli.php';
        require_once FLUENTCART_MIGRATOR_PLUGIN_PATH . 'Classes/EDD3/MigratorHelper.php';
        require_once FLUENTCART_MIGRATOR_PLUGIN_PATH . 'Classes/EDD3/PaymentMigrate.php';
    }

    public function canMigrate()
    {
        $this->loadEddClasses();
        return MigratorHelper::canMigrate();
    }

    public function getSources()
    {
        $manager = new SourceManager();

        return [
            'sources'        => $manager->sources(),
            'latest_summary' => $this->getLatestMigrationSummary($manager),
            'has_migration'  => (bool)get_option('__fluent_cart_edd3_migration_steps', false),
        ];
    }

    /**
     * Returns the most recently completed migration summary across every
     * registered source, so the intro screen shows the right source (EDD,
     * WooCommerce, ...) instead of always defaulting to EDD.
     */
    private function getLatestMigrationSummary(SourceManager $manager)
    {
        $latest = null;

        foreach ($manager->keys() as $key) {
            $migrator = $manager->resolve($key);
            if (!$migrator) {
                continue;
            }

            $summary = $migrator->getMigrationSummary();
            if (!is_array($summary)) {
                continue;
            }

            if (!isset($summary['source'])) {
                $summary['source'] = $key;
            }

            if ($latest === null) {
                $latest = $summary;
                continue;
            }

            $current = isset($summary['completed_at']) ? strtotime($summary['completed_at']) : 0;
            $best    = isset($latest['completed_at']) ? strtotime($latest['completed_at']) : 0;
            if ($current >= $best) {
                $latest = $summary;
            }
        }

        return $latest;
    }

    public function getEddStats()
    {
        global $wpdb;

        $this->loadEddClasses();

        $eddCli = new MigratorCli();
        $stats  = $eddCli->stats();

        $eddCustomersCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}edd_customers WHERE status != 'inactive'");

        // Count EDD customers with no successful orders (these won't be migrated during payment migration)
        $customersWithoutOrders = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT c.id)
            FROM {$wpdb->prefix}edd_customers c
            WHERE c.status != 'inactive'
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->prefix}edd_orders o
                WHERE o.customer_id = c.id
                AND o.status IN ('complete', 'partially_refunded', 'processing', 'edd_subscription', 'publish')
                LIMIT 1
            )"
        );

        // Count EDD customers already in FluentCart
        $fctCustomersCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}fct_customers");

        // Missing = EDD customers with no orders at all whose email isn't in FluentCart yet
        $missingCustomers = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT c.id)
            FROM {$wpdb->prefix}edd_customers c
            WHERE c.status != 'inactive'
            AND c.email COLLATE utf8mb4_unicode_520_ci NOT IN (SELECT email COLLATE utf8mb4_unicode_520_ci FROM {$wpdb->prefix}fct_customers)
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->prefix}edd_orders o
                WHERE o.customer_id = c.id
                LIMIT 1
            )"
        );

        $productsCount     = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}posts WHERE post_type = %s", 'download')
        );

        $hasSubscriptions = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}edd_subscriptions'") !== null;
        $subscriptionsCount = 0;
        if ($hasSubscriptions) {
            $subscriptionsCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}edd_subscriptions");
        }

        $hasLicenses = $wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}edd_licenses'") !== null;
        $licensesCount = 0;
        if ($hasLicenses) {
            $licensesCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}edd_licenses");
        }

        $couponsCount = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}edd_adjustments WHERE type = %s", 'discount')
        );

        $reviewAvailability = $this->getReviewAvailability();

        return [
            'products_count'      => $productsCount,
            'orders_count'        => $stats['order_count'],
            'transactions_count'  => $stats['transaction_count'],
            'customers_count'     => $eddCustomersCount,
            'customers_breakdown' => [
                'edd_total'           => $eddCustomersCount,
                'edd_without_orders'  => $customersWithoutOrders,
                'fct_total'           => $fctCustomersCount,
                'missing'             => $missingCustomers,
            ],
            'subscriptions_count' => $subscriptionsCount,
            'licenses_count'      => $licensesCount,
            'coupons_count'       => $couponsCount,
            'gateways'            => $stats['gateways'],
            'statuses'            => $stats['statuses'],
            'types'               => $stats['types'],
            'has_subscriptions'   => $hasSubscriptions,
            'has_licenses'        => $hasLicenses,

            'reviews_count'                 => ReviewMigrator::countReviews(),
            'reviews_replies_count'         => ReviewMigrator::countReplies(),
            'reviews_dropped_replies_count' => ReviewMigrator::countDroppedReplies(),
            'multiple_replies_allowed'      => ReviewMigrator::multipleRepliesAllowed(),
            'reviews_pending'               => $this->isReviewsStepDone() && $this->reviewsResumeCursor() !== null,
            'pro_active'                    => defined('FLUENTCART_PRO_PLUGIN_VERSION'),
            'reviews_available'             => $reviewAvailability['available'],
            'reviews_unavailable'           => [
                'reason'  => $reviewAvailability['reason'],
                'message' => $reviewAvailability['message'],
            ],
        ];
    }

    public function getStatus()
    {
        $migration = get_option('__fluent_cart_edd3_migration_steps', false);

        return [
            'migration'        => $migration,
            'failed_log_count' => $this->orderLogCount(),
            'recount_substeps' => $this->getRecountSubsteps(),
        ];
    }

    public function migrateProducts()
    {
        $this->maybeMigrateStoreSettings();

        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (is_array($migrationSteps) && ($migrationSteps['products'] ?? '') === 'yes') {
            return [
                'success'         => true,
                'step'            => 'products',
                'total'           => 0,
                'migrated'        => 0,
                'failed'          => 0,
                'errors'          => [],
                'skipped'         => true,
                'migration_state' => $migrationSteps,
            ];
        }

        $this->loadEddClasses();

        $eddCli  = new MigratorCli();
        $results = $eddCli->migrate_products(true);

        $success = 0;
        $failed  = 0;
        $errors  = [];

        foreach ($results as $eddId => $result) {
            if (is_wp_error($result)) {
                $failed++;
                $errors[] = [
                    'edd_id'  => $eddId,
                    'message' => $result->get_error_message(),
                ];
            } else {
                $success++;
            }
        }

        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (!is_array($migrationSteps)) {
            $migrationSteps = [];
        }
        $migrationSteps['products'] = 'yes';
        // Each product written above already got its mapped terms, so the
        // taxonomies step has nothing left to do — mark it done and skip a
        // redundant walk of the catalog. Editing the mapping re-opens it
        // (TaxonomyMap::save()).
        $migrationSteps[TaxonomyMap::STEP] = 'yes';
        update_option('__fluent_cart_edd3_migration_steps', $migrationSteps);

        return [
            'success'         => true,
            'step'            => 'products',
            'total'           => count($results),
            'migrated'        => $success,
            'failed'          => $failed,
            'errors'          => $errors,
            'migration_state' => $migrationSteps,
        ];
    }

    /**
     * Apply the taxonomy mapping to the migrated catalog. Same contract as the
     * other steps: skipped once complete, resumable, time-boxed.
     */
    public function migrateTaxonomies($page = null, $perPage = 100, $maxSeconds = 20)
    {
        return TaxonomyApplier::step($this->key(), $page, $perPage, $maxSeconds);
    }

    public function migrateTaxRates()
    {
        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (is_array($migrationSteps) && ($migrationSteps['tax_rates'] ?? '') === 'yes') {
            return [
                'success'         => true,
                'step'            => 'tax_rates',
                'skipped'         => true,
                'migration_state' => $migrationSteps,
            ];
        }

        $this->loadEddClasses();

        $eddCli = new MigratorCli();
        $result = $eddCli->migrateTaxRates();

        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (!is_array($migrationSteps)) {
            $migrationSteps = [];
        }
        $migrationSteps['tax_rates'] = 'yes';
        update_option('__fluent_cart_edd3_migration_steps', $migrationSteps);

        $result['step'] = 'tax_rates';
        $result['migration_state'] = $migrationSteps;

        return $result;
    }

    public function migrateCoupons()
    {
        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (is_array($migrationSteps) && ($migrationSteps['coupons'] ?? '') === 'yes') {
            return [
                'success'         => true,
                'step'            => 'coupons',
                'total'           => 0,
                'migrated'        => 0,
                'skipped'         => true,
                'migration_state' => $migrationSteps,
            ];
        }

        $this->loadEddClasses();

        $eddCli     = new MigratorCli();
        $createdIds = $eddCli->migrateCouponCodes();

        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (!is_array($migrationSteps)) {
            $migrationSteps = [];
        }
        $migrationSteps['coupons'] = 'yes';
        update_option('__fluent_cart_edd3_migration_steps', $migrationSteps);

        return [
            'success'         => true,
            'step'            => 'coupons',
            'total'           => count($createdIds),
            'migrated'        => count($createdIds),
            'migration_state' => $migrationSteps,
        ];
    }

    /**
     * Migrate payments/orders.
     *
     * In "timed" mode (default for REST/UI), processes pages in a loop for up to
     * $maxSeconds, then returns so the client can resume. This removes the need
     * for a user-facing batch-size setting.
     *
     * CLI callers pass a high $maxSeconds (or 0 to disable) and a large $perPage
     * since they don't have HTTP timeout concerns.
     */
    public function migratePayments($page = 1, $perPage = 100, $maxSeconds = 25)
    {
        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (is_array($migrationSteps) && ($migrationSteps['payments'] ?? '') === 'yes') {
            return [
                'success'         => true,
                'step'            => 'payments',
                'page'            => $page,
                'processed'       => 0,
                'has_more'        => false,
                'errors_in_batch' => 0,
                'skipped'         => true,
                'migration_state' => $migrationSteps,
            ];
        }

        $this->loadEddClasses();

        $startedAt      = time();
        $totalProcessed = 0;
        $hasMore        = true;

        while ($hasMore) {
            MigratorHelper::resetCaches();
            $eddCli  = new MigratorCli();
            $results = $eddCli->migratePayments($page, $perPage);

            $batchCount = $results ? $results->count() : 0;
            $hasMore    = $results !== null && !$results->isEmpty();
            $totalProcessed += $batchCount;

            $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
            if (!is_array($migrationSteps)) {
                $migrationSteps = [];
            }
            $migrationSteps['last_order_page'] = $page;
            update_option('__fluent_cart_edd3_migration_steps', $migrationSteps);

            if (!$hasMore) {
                break;
            }

            $page++;

            // Time-box: return to the client if we've been running long enough
            if ($maxSeconds > 0 && (time() - $startedAt) >= $maxSeconds) {
                break;
            }
        }

        // Finalize when no more rows
        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (!is_array($migrationSteps)) {
            $migrationSteps = [];
        }

        if (!$hasMore) {
            $migrationSteps['payments'] = 'yes';
            $eddCli = $eddCli ?? new MigratorCli();
            $eddCli->replaceVendorIpAddresses();
            update_option('__fluent_cart_edd3_migration_steps', $migrationSteps);
            $this->buildAndSaveSummary();
        }

        $errorsInBatch = $this->orderLogCount();

        return [
            'success'          => true,
            'step'             => 'payments',
            'page'             => $page,
            'processed'        => $totalProcessed,
            'has_more'         => $hasMore,
            'errors_in_batch'  => $errorsInBatch,
            'migration_state'  => $migrationSteps,
        ];
    }

    public function recountStats($substep)
    {
        $result = null;

        switch ($substep) {
            case 'fix_reactivations':
                $result = $this->fixReactivations();
                break;
            case 'fix_subs_uuid':
                $result = $this->fixSubsUuid();
                break;
            case 'coupons':
                $result = $this->recountCoupons();
                break;
            case 'customers':
                $result = $this->recountCustomers();
                break;
            case 'subscriptions':
                $result = $this->recountSubscriptions();
                // Mark recount as done and refresh summary after final substep
                $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
                if (!is_array($migrationSteps)) {
                    $migrationSteps = [];
                }
                $migrationSteps['recount'] = 'yes';
                update_option('__fluent_cart_edd3_migration_steps', $migrationSteps);
                $this->buildAndSaveSummary();
                break;
            default:
                return ['success' => false, 'message' => __('Unknown substep', 'fluent-cart-migrator')];
        }

        return $result;
    }

    public function recountCoupons()
    {
        $appliedCoupons = AppliedCoupon::whereHas('order', function ($query) {
            $query->whereIn('payment_status', ['paid', 'partially_refunded', 'require_capture']);
        })
            ->selectRaw('coupon_id, code, COUNT(*) as count')
            ->groupBy('coupon_id')
            ->whereNotNull('coupon_id')
            ->get();

        foreach ($appliedCoupons as $appliedCoupon) {
            fluentCart('db')->table('fct_coupons')
                ->where('id', $appliedCoupon->coupon_id)
                ->update(['use_count' => $appliedCoupon->count]);
        }

        return [
            'success'  => true,
            'substep'  => 'coupons',
            'recounted' => $appliedCoupons->count(),
        ];
    }

    /**
     * @param callable|null $onProgress Called per customer for progress reporting
     */
    public function migrateMissingCustomers($onProgress = null)
    {
        global $wpdb;

        $eddTable = $wpdb->prefix . 'edd_customers';
        $fctTable = $wpdb->prefix . 'fct_customers';

        // Get EDD customers with no orders at all, not yet in FluentCart
        $eddCustomers = $wpdb->get_results(
            "SELECT c.* FROM {$eddTable} c
            WHERE c.status != 'inactive'
            AND c.email COLLATE utf8mb4_unicode_520_ci NOT IN (SELECT email COLLATE utf8mb4_unicode_520_ci FROM {$fctTable})
            AND NOT EXISTS (
                SELECT 1 FROM {$wpdb->prefix}edd_orders o
                WHERE o.customer_id = c.id
                LIMIT 1
            )"
        );

        $migrated = 0;

        foreach ($eddCustomers as $eddCustomer) {
            $userId = !empty($eddCustomer->user_id) ? (int) $eddCustomer->user_id : 0;
            $data = [
                'email'     => $eddCustomer->email,
                'full_name' => MigratorHelper::getCustomerNameFromEdd($eddCustomer),
                'user_id'   => $userId,
            ];

            // Get additional data from WP user if linked
            if ($userId) {
                $user = get_user_by('ID', $userId);
                if ($user) {
                    $data['first_name'] = $user->first_name;
                    $data['last_name'] = $user->last_name;
                }
            }

            // Split full_name into first_name/last_name if not already set
            $data = MigratorHelper::maybeExplodeFullName($data);

            Customer::create($data);
            $migrated++;

            if ($onProgress) {
                $onProgress($eddCustomer);
            }
        }

        return [
            'success'  => true,
            'migrated' => $migrated,
        ];
    }

    public function recountCustomers($onProgress = null)
    {
        $completed  = false;
        $page       = 1;
        $perPage    = 100;
        $totalCount = 0;

        while (!$completed) {
            $customers = Customer::orderBy('id', 'ASC')
                ->limit($perPage)
                ->offset(($page - 1) * $perPage)
                ->get();

            if ($customers->isEmpty()) {
                $completed = true;
                break;
            }

            foreach ($customers as $customer) {
                $orders = \FluentCart\App\Models\Order::query()
                    ->where('customer_id', $customer->id)
                    ->with('transactions')
                    ->get();

                $totalPayments = [];
                $ltv = 0;

                foreach ($orders as $order) {
                    $netPaid = $order->total_paid - $order->total_refund;
                    if ($netPaid <= 0) {
                        continue;
                    }
                    $ltv += $netPaid;

                    foreach ($order->transactions as $transaction) {
                        if ($transaction->status == 'succeeded') {
                            if (empty($totalPayments[$order['currency']])) {
                                $totalPayments[$order['currency']] = $transaction['total'];
                            } else {
                                $totalPayments[$order['currency']] += $transaction['total'];
                            }
                        }
                    }

                    $totalPayments = array_map('intval', $totalPayments);
                }

                $purchaseCount = $orders->count();
                App::db()->table('fct_customers')->where('id', $customer->id)->update([
                    'user_id'             => $customer->getWpUserId(true),
                    'purchase_value'      => $totalPayments,
                    'ltv'                 => $ltv,
                    'aov'                 => $purchaseCount > 0 ? (int)($ltv / $purchaseCount) : 0,
                    'purchase_count'      => $purchaseCount,
                    'first_purchase_date' => $orders->min('created_at') . '',
                    'last_purchase_date'  => $orders->max('created_at') . '',
                ]);

                $totalCount++;

                if ($onProgress) {
                    $onProgress($customer);
                }
            }

            $page++;
        }

        return [
            'success'   => true,
            'substep'   => 'customers',
            'recounted' => $totalCount,
        ];
    }

    /**
     * @param callable|null $onProgress Called per subscription for progress reporting
     */
    public function recountSubscriptions($onProgress = null)
    {
        $completed  = false;
        $page       = 1;
        $perPage    = 100;
        $totalCount = 0;

        while (!$completed) {
            $subscriptions = Subscription::orderBy('id', 'ASC')
                ->limit($perPage)
                ->offset(($page - 1) * $perPage)
                ->get();

            if ($subscriptions->isEmpty()) {
                $completed = true;
                break;
            }

            $keyedSubscriptions = [];
            $parentOrderIds     = [];

            foreach ($subscriptions as $subscription) {
                if ($onProgress) {
                    $onProgress($subscription);
                }

                $keyedSubscriptions[$subscription->parent_order_id] = $subscription;
                $parentOrderIds[] = $subscription->parent_order_id;
            }

            $renewals = \FluentCart\App\Models\Order::query()
                ->where(function ($query) use ($parentOrderIds) {
                    $query->whereIn('id', $parentOrderIds)
                        ->orWhereIn('parent_id', $parentOrderIds);
                })
                ->whereIn('payment_status', ['paid', 'partially_refunded'])
                ->get();

            $counts = [];
            foreach ($renewals as $renewal) {
                $key = $renewal->parent_id ?: $renewal->id;
                if (!isset($counts[$key])) {
                    $counts[$key] = 0;
                }
                $counts[$key]++;
            }

            foreach ($counts as $orderId => $count) {
                if (!isset($keyedSubscriptions[$orderId])) {
                    continue;
                }

                $hasChanges = false;
                $subscription = $keyedSubscriptions[$orderId];

                if ($subscription->bill_count != $count) {
                    $subscription->bill_count = $count;
                    $hasChanges = true;
                }

                if ($subscription->bill_times > 0 && $subscription->bill_count >= $subscription->bill_times) {
                    $subscription->status = 'completed';
                    $hasChanges = true;
                }

                if ($hasChanges) {
                    unset($subscription->preventsLazyLoading);
                    $subscription->save();
                }

                $totalCount++;
            }

            $page++;
        }

        return [
            'success'   => true,
            'substep'   => 'subscriptions',
            'recounted' => $totalCount,
        ];
    }

    /**
     * @param callable|null $onLog Called with ($type, $message) for logging skipped items
     */
    public function fixReactivations($onLog = null)
    {
        $orphans = OrderTransaction::where('order_type', 'renewal')
            ->whereDoesntHave('subscription')
            ->get();

        $fixedCount = 0;

        foreach ($orphans as $orphan) {
            $order = $orphan->order;
            $parentOrderId = $order->parent_id;

            if (!$parentOrderId) {
                if ($onLog) {
                    $onLog('skip', 'No Parent Order for Order ID: ' . $order->id);
                }
                continue;
            }

            $rightSubscription = Subscription::where('parent_order_id', $parentOrderId)
                ->orderBy('id', 'DESC')
                ->first();

            if (!$rightSubscription) {
                if ($onLog) {
                    $onLog('skip', 'No Subscription Found for Parent Order ID: ' . $parentOrderId . ' - Order ID: ' . $order->id);
                }
                continue;
            }

            $orphan->subscription_id = $rightSubscription->id;
            $orphan->save();

            $rightSubscription->reSyncFromRemote();
            $fixedCount++;
        }

        return [
            'success' => true,
            'fixed'   => $fixedCount,
            'total'   => $orphans->count(),
        ];
    }

    public function fixSubsUuid()
    {
        $subscriptions = Subscription::query()
            ->whereNull('uuid')
            ->orWhere('uuid', '')
            ->get();

        foreach ($subscriptions as $subscription) {
            $subscription->uuid = md5($subscription->id . wp_generate_uuid4() . microtime(true));
            $subscription->save();
        }

        return [
            'success' => true,
            'fixed'   => $subscriptions->count(),
        ];
    }

    /**
     * @param callable|null $onIssue Called with ($type, $message) for each issue found
     */
    public function verifyLicenses($onIssue = null)
    {
        $this->loadEddClasses();

        $issues = [];
        $page = 1;
        $totalChecked = 0;

        while (true) {
            $eddLicenses = fluentCart('db')->table('edd_licenses')
                ->limit(100)
                ->offset(($page - 1) * 100)
                ->get();

            if (!$eddLicenses->count()) {
                break;
            }

            foreach ($eddLicenses as $eddLicense) {
                $totalChecked++;
                $fluentLicense = fluentCart('db')->table('fct_licenses')
                    ->where('license_key', $eddLicense->license_key)
                    ->first();

                if (!$fluentLicense) {
                    if ($eddLicense->status == 'expired') {
                        $msg = '404 Expired: ' . $eddLicense->license_key . ' => ' . $eddLicense->id;
                        if ($onIssue) {
                            $onIssue('expired', $msg);
                        }
                        continue;
                    }

                    $payment = fluentCart('db')->table('posts')
                        ->where('post_type', 'edd_payment')
                        ->where('ID', $eddLicense->payment_id)
                        ->first();

                    if ($payment && $payment->post_status != 'failed') {
                        $issue = [
                            'type'        => 'missing',
                            'license_key' => $eddLicense->license_key,
                            'edd_id'      => $eddLicense->id,
                            'payment_id'  => $payment->ID,
                            'message'     => 'License not found: ' . $eddLicense->license_key . ' => ' . $eddLicense->id . ' => ' . $payment->ID,
                        ];
                        $issues[] = $issue;
                        if ($onIssue) {
                            $onIssue('missing', $issue['message']);
                        }
                    }

                    continue;
                }

                if ($fluentLicense->status != $eddLicense->status) {
                    $issue = [
                        'type'        => 'status_mismatch',
                        'license_key' => $eddLicense->license_key,
                        'edd_status'  => $eddLicense->status,
                        'fct_status'  => $fluentLicense->status,
                        'message'     => 'License Status Mismatch: ' . $eddLicense->license_key . ' => EDD: ' . $eddLicense->status . ' => Fluent: ' . $fluentLicense->status,
                    ];
                    $issues[] = $issue;
                    if ($onIssue) {
                        $onIssue('status_mismatch', $issue['message']);
                    }
                }
            }

            $page++;
        }

        return [
            'success'       => true,
            'total_checked' => $totalChecked,
            'issues_count'  => count($issues),
            'issues'        => $issues,
        ];
    }

    public function getLogs()
    {
        $logs    = MigrationLog::all(self::FAILED_LOG_OPTION);
        $entries = MigrationLog::entries($logs);

        $slim = array_map(function ($entry) {
            unset($entry['hint']);
            return $entry;
        }, $entries);

        return [
            'logs'    => $logs,
            'count'   => count($logs),
            'entries' => $slim,
            'counts'  => MigrationLog::counts($entries),
            'groups'  => MigrationLog::groups($entries),
        ];
    }

    public function buildAndSaveSummary()
    {
        $this->loadEddClasses();

        $migrationSteps = get_option('__fluent_cart_edd3_migration_steps', []);
        if (!is_array($migrationSteps)) {
            $migrationSteps = [];
        }

        $reviewEntries = $this->reviewLogEntries();
        $reviewCounts  = MigrationLog::counts($reviewEntries);

        $summary = [
            'source'       => 'edd',
            'completed_at' => current_time('mysql'),
            'has_licenses' => false,
            'steps'        => [
                'products'   => ['done' => ($migrationSteps['products'] ?? '') === 'yes'],
                'taxonomies' => ['done' => ($migrationSteps['taxonomies'] ?? '') === 'yes'],
                'tax_rates'  => ['done' => ($migrationSteps['tax_rates'] ?? '') === 'yes'],
                'coupons'   => ['done' => ($migrationSteps['coupons'] ?? '') === 'yes'],
                'payments'  => [
                    'done'   => ($migrationSteps['payments'] ?? '') === 'yes',
                    'errors' => $this->orderLogCount(),
                ],
                'reviews'   => [
                    'done'            => ($migrationSteps['reviews'] ?? '') === 'yes',
                    'migrated'        => $this->migratedReviewsCount(),
                    'skipped_replies' => $this->skippedRepliesCount($reviewEntries),
                    'skipped'         => $reviewCounts['skipped'],
                    'failed'          => $reviewCounts['failed'],
                ],
                'recount'   => ['done' => ($migrationSteps['recount'] ?? '') === 'yes'],
            ],
            'stats'        => [],
        ];

        // Gather counts from the EDD source tables
        try {
            $stats = $this->getEddStats();
            $summary['stats'] = [
                'products'      => $stats['products_count'] ?? 0,
                'orders'        => $stats['orders_count'] ?? 0,
                'customers'     => $stats['customers_count'] ?? 0,
                'subscriptions' => $stats['subscriptions_count'] ?? 0,
                'licenses'      => $stats['licenses_count'] ?? 0,
                'coupons'       => $stats['coupons_count'] ?? 0,
            ];
            $summary['has_licenses'] = !empty($stats['has_licenses']) && ($stats['licenses_count'] ?? 0) > 0;
        } catch (\Exception $e) {
            // Stats may not be available if EDD tables were removed
        }

        update_option('__fluent_cart_migration_summary', $summary, false);

        return $summary;
    }

    public function getMigrationSummary()
    {
        return get_option('__fluent_cart_migration_summary', null);
    }

    public function wipeMigratedData()
    {
        global $wpdb;

        delete_option('__fluent_cart_edd3_migration_steps');
        delete_option('_fluent_edd_failed_payment_logs');
        delete_option('__fluent_cart_migration_summary');
        delete_option('fluent_cart_plugin_once_activated');

        $wpdb->query("SET SESSION FOREIGN_KEY_CHECKS=0;");
        try {
            DBMigrator::refresh();
        } catch (\Exception $e) {
            // Ignore
        }
        $wpdb->query("SET SESSION FOREIGN_KEY_CHECKS=1;");

        $wpdb->query("DELETE pm FROM {$wpdb->prefix}postmeta pm INNER JOIN {$wpdb->prefix}posts p ON pm.post_id = p.ID WHERE p.post_type = 'fluent-products'");
        $wpdb->query("DELETE FROM {$wpdb->prefix}posts WHERE post_type = 'fluent-products'");

        $postmetas = ['_edd_migrated_from', '_fcart_migrated_id', '__edd_migrated_variation_maps'];
        foreach ($postmetas as $postMeta) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}postmeta WHERE meta_key = %s", $postMeta));
        }

        // The reviews table was just recreated, so these ids now name nothing.
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->commentmeta} WHERE meta_key = %s", ReviewMigrator::EDD_TO_REVIEW_META));

        return [
            'success' => true,
            'message' => __('All migrated data and migration state have been reset.', 'fluent-cart-migrator'),
        ];
    }

    public function resetMigration()
    {
        if (!defined('FLUENT_CART_DEV_MODE') || !FLUENT_CART_DEV_MODE) {
            return new \WP_Error(
                'dev_mode_required',
                __('Reset is only available in dev mode. Define FLUENT_CART_DEV_MODE in wp-config.php.', 'fluent-cart-migrator'),
                ['status' => 403]
            );
        }

        return $this->wipeMigratedData();
    }

    private function maybeMigrateStoreSettings()
    {
        $eddSettings = get_option('edd_settings', []);
        if (empty($eddSettings)) {
            return;
        }

        $storeSettings = new StoreSettings();
        $existingSettings = get_option('fluent_cart_store_settings', []);

        $settingsMap = [
            'entity_name'          => 'store_name',
            'business_address'     => 'store_address1',
            'business_address_2'   => 'store_address2',
            'business_city'        => 'store_city',
            'base_state'           => 'store_state',
            'base_country'         => 'store_country',
            'business_postal_code' => 'store_postcode',
            'currency'             => 'currency',
        ];

        $toUpdate = [];

        foreach ($settingsMap as $eddKey => $fctKey) {
            $eddValue = $eddSettings[$eddKey] ?? '';
            $existingValue = $existingSettings[$fctKey] ?? '';

            if (!empty($eddValue) && empty($existingValue)) {
                $toUpdate[$fctKey] = $eddValue;
            }
        }

        $eddCurrencyPosition = $eddSettings['currency_position'] ?? '';
        $existingCurrencyPosition = $existingSettings['currency_position'] ?? '';
        if (!empty($eddCurrencyPosition) && empty($existingCurrencyPosition)) {
            $toUpdate['currency_position'] = $eddCurrencyPosition;
        }

        $eddDecimalSep = $eddSettings['decimal_separator'] ?? '';
        $existingDecimalSep = $existingSettings['decimal_separator'] ?? '';
        if (!empty($eddDecimalSep) && empty($existingDecimalSep)) {
            $toUpdate['decimal_separator'] = $eddDecimalSep === ',' ? 'comma' : 'dot';
        }

        if (!empty($toUpdate)) {
            $storeSettings->save($toUpdate);
        }
    }
}
