<?php

namespace FluentCartMigrator\Classes\Repair;

use FluentCart\App\App;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\API\API;
use FluentCart\App\Modules\Subscriptions\Services\SystemChargeService;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Payments\SubscriptionHelper;
use FluentCart\Framework\Support\Arr;

/**
 * One-off repair for WooCommerce subscriptions migrated by 1.1.1 or older as
 * manual although their Stripe card was saved (Payment Plugins for Stripe keys
 * were not read). Reads the WooCommerce tables directly: WooCommerce may be off.
 */
class StripeSubscriptionRepair
{
    const UNDO_META = 'fct_migrator_stripe_repair';

    const BATCH_LIMIT = 20;

    const EVALUATED_STATUSES = [
        Status::SUBSCRIPTION_ACTIVE,
        Status::SUBSCRIPTION_TRIALING,
        Status::SUBSCRIPTION_PAST_DUE,
    ];

    private $gatewayCheck = null;

    /**
     * Read-only: writes nothing, one Stripe GET per evaluated subscription.
     *
     * @return array{rows:array,total:int,next_offset:int|null}
     */
    public function preview(array $excludeIds, int $offset, int $limit)
    {
        $limit      = max(1, min(static::BATCH_LIMIT, $limit));
        $offset     = max(0, $offset);
        $candidates = $this->candidates();
        $page       = array_slice($candidates, $offset, $limit);

        $rows = [];
        foreach ($page as $subscription) {
            $rows[] = $this->evaluate($subscription, $excludeIds);
        }

        $next = $offset + count($page);

        return [
            'rows'        => $rows,
            'total'       => count($candidates),
            'next_offset' => $next < count($candidates) ? $next : null,
        ];
    }

    /**
     * @return array{results:array}
     */
    public function apply(array $ids, array $excludeIds)
    {
        $candidates = [];
        foreach ($this->candidates() as $subscription) {
            $candidates[(int) $subscription->id] = true;
        }

        $results = [];
        foreach (array_slice(array_values(array_unique($ids)), 0, static::BATCH_LIMIT) as $id) {
            if (!isset($candidates[$id])) {
                $results[] = $this->result($id, 'skipped', __('Not a subscription this repair can change.', 'fluent-cart-migrator'));
                continue;
            }

            $results[] = $this->applyOne($id, $excludeIds);
        }

        return ['results' => $results];
    }

    private function applyOne($id, array $excludeIds)
    {
        global $wpdb;
        $lockName = 'fct_migrator_stripe_repair_' . $id;
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 10)) !== '1') {
            return $this->result($id, 'skipped', __('Busy, try again.', 'fluent-cart-migrator'));
        }

        try {
            $subscription = Subscription::query()->where('id', $id)->first();
            if (!$subscription || !$this->isCandidate($subscription)) {
                return $this->result($id, 'skipped', __('Changed since preview: no longer a manual Stripe subscription.', 'fluent-cart-migrator'));
            }

            $row = $this->evaluate($subscription, $excludeIds);
            if ($row['verdict'] !== 'convert') {
                /* translators: 1: reason the subscription is skipped */
                return $this->result($id, 'skipped', sprintf(__('Changed since preview: %1$s', 'fluent-cart-migrator'), $row['reason']), $row);
            }

            $config       = is_array($subscription->config) ? $subscription->config : [];
            $previousUndo = $subscription->getMeta(static::UNDO_META, null);

            $subscription->updateMeta(static::UNDO_META, [
                'collection_method'      => $subscription->collection_method,
                'vendor_customer_id'     => $subscription->vendor_customer_id,
                'current_payment_method' => $subscription->current_payment_method,
                'vendor_subscription_id' => $subscription->vendor_subscription_id,
                'active_payment_method'  => $subscription->getMeta('active_payment_method', null),
                'config'                 => $config,
                'repaired_at'            => gmdate('Y-m-d H:i:s'),
            ]);

            try {
                $converted = SystemChargeService::promoteToSystem($subscription, $row['billing_info'], $row['customer_id'], 'stripe');
            } catch (\Throwable $e) {
                // promoteToSystem() commits before its log and action, so a throw there leaves the row converted.
                if (Subscription::query()->where('id', $id)->value('collection_method') === 'system') {
                    return $this->result($id, 'converted', $e->getMessage(), $row);
                }
                $this->restoreUndo($subscription, $previousUndo);
                return $this->result($id, 'skipped', $e->getMessage(), $row);
            }

            if (!$converted) {
                $this->restoreUndo($subscription, $previousUndo);
                return $this->result($id, 'skipped', __('Not converted.', 'fluent-cart-migrator'), $row);
            }

            $wcSubId = (string) Arr::get($config, 'wc_subscription_id', '');
            if ($wcSubId !== '' && (string) $subscription->vendor_subscription_id === $wcSubId) {
                Subscription::query()->where('id', $id)->update(['vendor_subscription_id' => null]);
            }

            $subscription->addLog(
                __('Stripe payment method linked by migrator repair', 'fluent-cart-migrator'),
                /* translators: 1: payment method label, 2: Stripe customer id */
                sprintf(__('Linked %1$s on Stripe customer %2$s. Future renewals are charged automatically.', 'fluent-cart-migrator'), $row['method'], $row['customer_id']),
                'info'
            );

            return $this->result($id, 'converted', __('Converted to automatic renewal.', 'fluent-cart-migrator'), $row);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
        }
    }

    private function restoreUndo($subscription, $previousUndo)
    {
        if ($previousUndo) {
            $subscription->updateMeta(static::UNDO_META, $previousUndo);
        } else {
            $subscription->deleteMeta(static::UNDO_META);
        }
    }

    private function result($id, $status, $reason, $row = null)
    {
        return [
            'id'        => (int) $id,
            'wc_sub_id' => $row ? $row['wc_sub_id'] : null,
            'customer'  => $row ? $row['customer'] : '',
            'status'    => $status,
            'reason'    => $reason,
        ];
    }

    /**
     * Migrated WooCommerce subscriptions still on manual Stripe renewal, by id.
     *
     * @return Subscription[]
     */
    private function candidates()
    {
        $subscriptions = Subscription::query()
            ->where('collection_method', 'manual')
            ->where('current_payment_method', 'stripe')
            ->whereIn('status', array_merge(static::EVALUATED_STATUSES, [Status::SUBSCRIPTION_EXPIRED]))
            ->where('config', 'like', '%"wc_subscription_id"%')
            ->orderBy('id', 'ASC')
            ->get();

        $list = [];
        foreach ($subscriptions as $subscription) {
            if ($this->isCandidate($subscription)) {
                $list[] = $subscription;
            }
        }

        return $list;
    }

    private function isCandidate($subscription)
    {
        $config = is_array($subscription->config) ? $subscription->config : [];

        return $subscription->collection_method === 'manual'
            && $subscription->current_payment_method === 'stripe'
            && in_array($subscription->status, array_merge(static::EVALUATED_STATUSES, [Status::SUBSCRIPTION_EXPIRED]), true)
            && Arr::get($config, 'migration_source') === 'woocommerce'
            && (int) Arr::get($config, 'wc_subscription_id') > 0;
    }

    private function evaluate($subscription, array $excludeIds)
    {
        $config   = is_array($subscription->config) ? $subscription->config : [];
        $customer = $subscription->customer;
        $parent   = $subscription->parent_order_id ? Order::query()->where('id', $subscription->parent_order_id)->first() : null;

        $row = [
            'id'                => (int) $subscription->id,
            'wc_sub_id'         => (int) Arr::get($config, 'wc_subscription_id'),
            'customer'          => $customer ? trim($customer->first_name . ' ' . $customer->last_name) : '',
            'email'             => $customer ? (string) $customer->email : '',
            'amount'            => html_entity_decode(Helper::toDecimal($subscription->recurring_total, true, $subscription->currency), ENT_QUOTES, 'UTF-8'),
            'currency'          => (string) $subscription->currency,
            'next_billing_date' => (string) $subscription->next_billing_date,
            'status'            => (string) $subscription->status,
            'method'            => '',
            'mode'              => $parent ? (string) $parent->mode : '',
            'open_invoices'     => $this->openInvoices($subscription),
            'verdict'           => 'skip',
            'reason_code'       => '',
            'reason'            => '',
            'customer_id'       => '',
            'billing_info'      => null,
        ];

        if (in_array((int) $subscription->id, $excludeIds, true)) {
            return $this->skip($row, 'excluded', __('Excluded.', 'fluent-cart-migrator'));
        }

        if ($subscription->status === Status::SUBSCRIPTION_EXPIRED) {
            return $this->skip($row, 'expired', __('Expired, ask the client.', 'fluent-cart-migrator'));
        }

        $wcSub = $this->readWooSubscription($row['wc_sub_id']);
        if (!$wcSub) {
            return $this->skip($row, 'wc_sub_missing', __('WooCommerce subscription not found.', 'fluent-cart-migrator'));
        }

        if (filter_var(Arr::get($wcSub['meta'], '_requires_manual_renewal'), FILTER_VALIDATE_BOOLEAN)) {
            return $this->skip($row, 'manual_renewal', __('Set to manual renewal in WooCommerce.', 'fluent-cart-migrator'));
        }

        if (strpos($wcSub['payment_method'], 'woocommerce_payments') === 0) {
            return $this->skip($row, 'woopayments', __('Paid with WooPayments, not covered by this repair.', 'fluent-cart-migrator'));
        }

        $pair = $this->stripePair($wcSub['meta']);
        if (!$pair) {
            return $this->skip($row, 'no_saved_card', __('No reusable Stripe payment method saved.', 'fluent-cart-migrator'));
        }
        $row['customer_id'] = $pair['customer'];

        $gatewayError = $this->gatewayError();
        if ($gatewayError) {
            return $this->skip($row, $gatewayError[0], $gatewayError[1]);
        }

        if (!SubscriptionHelper::canProcessInMode($row['mode'])) {
            /* translators: 1: order mode (live/test) */
            return $this->skip($row, 'mode_mismatch', sprintf(__('Order is in %1$s mode, not the store mode.', 'fluent-cart-migrator'), $row['mode'] ?: '-'));
        }

        // Renewals charge with the parent order's mode key (RenewalService copies it), not the store's.
        $paymentMethod = (new API())->getStripeObject('payment_methods/' . $pair['token'], [], $row['mode'] ?: 'current');
        if (is_wp_error($paymentMethod)) {
            if (Arr::get((array) $paymentMethod->get_error_data(), 'error.code') === 'resource_missing') {
                return $this->skip($row, 'pm_not_found', __('Payment method not found in Stripe.', 'fluent-cart-migrator'));
            }
            /* translators: 1: Stripe error message */
            return $this->skip($row, 'stripe_error', sprintf(__('Stripe error: %1$s', 'fluent-cart-migrator'), $paymentMethod->get_error_message()));
        }

        if (!is_array($paymentMethod) || Arr::get($paymentMethod, 'id') !== $pair['token']) {
            return $this->skip($row, 'pm_not_found', __('Payment method not found in Stripe.', 'fluent-cart-migrator'));
        }

        $row['method'] = $this->methodLabel($paymentMethod);

        if ((string) Arr::get($paymentMethod, 'customer') !== $pair['customer']) {
            return $this->skip($row, 'pm_customer_mismatch', __('Card not on that Stripe customer.', 'fluent-cart-migrator'));
        }

        // Same shape core's Stripe confirmation saves after a checkout.
        $billingInfo                     = PaymentHelper::parsePaymentMethodDetails('stripe', $paymentMethod);
        $billingInfo['vendor_method_id'] = $pair['token'];

        $row['billing_info'] = $billingInfo;
        $row['verdict']      = 'convert';
        $row['reason_code']  = 'ok';
        $row['reason']       = __('Will convert.', 'fluent-cart-migrator');

        return $row;
    }

    private function skip(array $row, $code, $reason)
    {
        $row['verdict']     = 'skip';
        $row['reason_code'] = $code;
        $row['reason']      = $reason;

        return $row;
    }

    /**
     * Official Stripe pair first, else Payment Plugins' pair; never one key from each.
     *
     * @return array{customer:string,token:string}|null
     */
    private function stripePair(array $meta)
    {
        $customer = (string) Arr::get($meta, '_stripe_customer_id', '');
        $token    = (string) Arr::get($meta, '_stripe_source_id', '');

        if ($customer === '' || strpos($token, 'pm_') !== 0) {
            $customer = (string) Arr::get($meta, '_wc_stripe_customer', '');
            $token    = (string) Arr::get($meta, '_payment_method_token', '');
            if (strpos($customer, 'cus_') !== 0) {
                return null;
            }
        }

        if (!preg_match('/^pm_[A-Za-z0-9]+$/', $token)) {
            return null;
        }

        return ['customer' => $customer, 'token' => $token];
    }

    /**
     * @return array{0:string,1:string}|null reason code and text when FluentCart cannot auto-charge
     */
    private function gatewayError()
    {
        if ($this->gatewayCheck !== null) {
            return $this->gatewayCheck ?: null;
        }

        $this->gatewayCheck = false;
        $gateway            = App::gateway('stripe');

        if (!method_exists(SystemChargeService::class, 'promoteToSystem')) {
            $this->gatewayCheck = ['fluentcart_outdated', __('Update FluentCart to 2.3.2 or later.', 'fluent-cart-migrator')];
        } elseif (!SystemChargeService::isSystemBillingEnabled()) {
            $this->gatewayCheck = ['system_billing_disabled', __('Automatic charging is turned off on this site.', 'fluent-cart-migrator')];
        } elseif (!$gateway instanceof AbstractPaymentGateway || !$gateway->has('system_subscription')) {
            $this->gatewayCheck = ['gateway_unavailable', __('FluentCart Stripe cannot charge renewals automatically.', 'fluent-cart-migrator')];
        }

        return $this->gatewayCheck ?: null;
    }

    private function methodLabel(array $paymentMethod)
    {
        $type = (string) Arr::get($paymentMethod, 'type', '');

        if ($type === 'card') {
            return trim(sprintf(
                '%1$s •••• %2$s (%3$s/%4$s)',
                ucfirst((string) Arr::get($paymentMethod, 'card.brand', 'card')),
                Arr::get($paymentMethod, 'card.last4', ''),
                Arr::get($paymentMethod, 'card.exp_month', ''),
                Arr::get($paymentMethod, 'card.exp_year', '')
            ));
        }

        $details = (array) Arr::get($paymentMethod, $type, []);
        $label   = (string) Arr::get($details, 'bank_name', $type);
        $last4   = (string) Arr::get($details, 'last4', '');

        return $last4 !== '' ? $label . ' •••• ' . $last4 : $label;
    }

    private function openInvoices($subscription)
    {
        if (!$subscription->parent_order_id) {
            return [];
        }

        $orders = Order::query()
            ->where('parent_id', $subscription->parent_order_id)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->whereIn('payment_status', [Status::PAYMENT_PENDING, Status::PAYMENT_SCHEDULED])
            ->orderBy('id', 'ASC')
            ->get(['id', 'invoice_no']);

        $list = [];
        foreach ($orders as $order) {
            $list[] = ['id' => (int) $order->id, 'invoice_no' => (string) $order->invoice_no];
        }

        return $list;
    }

    /**
     * @return array{payment_method:string,meta:array<string,string>}|null
     */
    private function readWooSubscription($wcSubId)
    {
        global $wpdb;

        if ($wcSubId <= 0) {
            return null;
        }

        $keys = ['_requires_manual_renewal', '_stripe_customer_id', '_stripe_source_id', '_wc_stripe_customer', '_payment_method_token', '_payment_method'];
        $in   = implode(',', array_fill(0, count($keys), '%s'));

        if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
            $order = $wpdb->get_row($wpdb->prepare(
                "SELECT id, payment_method FROM {$wpdb->prefix}wc_orders WHERE id = %d AND type = 'shop_subscription'",
                $wcSubId
            ));
            if (!$order) {
                return null;
            }
            $method = (string) $order->payment_method;
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT meta_key, meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key IN ($in) ORDER BY id ASC",
                array_merge([$wcSubId], $keys)
            ));
        } else {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID = %d AND post_type = 'shop_subscription'",
                $wcSubId
            ));
            if (!$exists) {
                return null;
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ($in) ORDER BY meta_id ASC",
                array_merge([$wcSubId], $keys)
            ));
            $method = null;
        }

        $meta = [];
        foreach ((array) $rows as $metaRow) {
            $meta[$metaRow->meta_key] = (string) $metaRow->meta_value;
        }

        return [
            'payment_method' => $method !== null ? (string) $method : (string) Arr::get($meta, '_payment_method', ''),
            'meta'           => $meta,
        ];
    }
}
