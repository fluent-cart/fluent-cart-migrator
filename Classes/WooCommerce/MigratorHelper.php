<?php

namespace FluentCartMigrator\Classes\WooCommerce;

use FluentCart\App\Helpers\Status;
use FluentCartMigrator\Classes\Support\Money;

/**
 * WooCommerce-source helpers: id-mapping meta keys, money conversion (delegates
 * to the shared Support\Money), WC date/currency getters, and the WC→FluentCart
 * status/stock/fulfillment maps.
 *
 * The source-agnostic concerns that used to live here — customer find-or-create,
 * order cascade delete, SKU de-duplication, and runtime memory hygiene — now
 * live in Classes/Load and Classes/Support and are shared with every source.
 */
class MigratorHelper
{
    const UNMARKED_AS_LIVE_OPTION = '__fluent_cart_migrator_woo_unmarked_as_live';

    /**
     * Gateway ids only Payment Plugins for Stripe uses.
     */
    const PAYMENT_PLUGINS_STRIPE_GATEWAYS = [
        'stripe_cc', 'stripe_upm', 'stripe_applepay', 'stripe_googlepay', 'stripe_payment_request',
        'stripe_link_checkout', 'stripe_amazonpay', 'stripe_ach', 'stripe_bacs', 'stripe_becs',
        'stripe_afterpay', 'stripe_billie', 'stripe_bizum', 'stripe_fpx', 'stripe_grabpay',
        'stripe_konbini', 'stripe_mbway', 'stripe_mobilepay', 'stripe_paybybank', 'stripe_paynow',
        'stripe_promptpay', 'stripe_revolut', 'stripe_satispay', 'stripe_scalapay', 'stripe_swish',
        'stripe_twint', 'stripe_wechat', 'stripe_wero', 'stripe_zip',
    ];

    /**
     * Gateway ids both Payment Plugins for Stripe and the official plugin use.
     */
    const SHARED_STRIPE_GATEWAYS = [
        'stripe_affirm', 'stripe_alipay', 'stripe_bancontact', 'stripe_blik', 'stripe_boleto',
        'stripe_cashapp', 'stripe_eps', 'stripe_giropay', 'stripe_ideal', 'stripe_klarna',
        'stripe_multibanco', 'stripe_oxxo', 'stripe_p24', 'stripe_sepa', 'stripe_sofort',
    ];

    /**
     * Meta key written on the WooCommerce product holding the migrated FC product id.
     */
    const WC_TO_FCT_META = '_fct_migrated_id';

    /**
     * Meta key written on the FC product holding the source WooCommerce product id.
     */
    const FCT_FROM_WC_META = '_wc_migrated_from';

    /**
     * Meta key on the FC product mapping WC variation id => FC variation id.
     */
    const VARIATION_MAP_META = '__wc_migrated_variation_maps';

    /**
     * Convert a WooCommerce decimal amount to FluentCart minor units (cents).
     */
    public static function toCents($number, $currency = '')
    {
        if (!$currency) {
            $currency = self::storeCurrency();
        }

        return Money::toCents($number, $currency, 'woocommerce');
    }

    public static function storeCurrency()
    {
        if (function_exists('get_woocommerce_currency')) {
            return get_woocommerce_currency();
        }

        return 'USD';
    }

    /**
     * Format a WC_DateTime (or null) to a MySQL datetime string.
     *
     * @param \WC_DateTime|null $wcDateTime
     */
    public static function date($wcDateTime)
    {
        if ($wcDateTime instanceof \WC_DateTime) {
            return $wcDateTime->date('Y-m-d H:i:s');
        }

        return current_time('mysql');
    }

    /**
     * Map a WooCommerce stock status to FluentCart's.
     */
    public static function stockStatus($wcStatus)
    {
        $maps = [
            'instock'     => 'in-stock',
            'outofstock'  => 'out-of-stock',
            'onbackorder' => 'in-stock',
        ];

        return $maps[$wcStatus] ?? 'in-stock';
    }

    /**
     * 'digital' when the product/variation is virtual or downloadable, else 'physical'.
     * External/affiliate products only link out — nothing ships, so they are
     * treated as digital regardless of their virtual/downloadable flags.
     *
     * @param \WC_Product $product
     */
    public static function fulfillmentType($product)
    {
        if (method_exists($product, 'is_type') && $product->is_type('external')) {
            return 'digital';
        }

        return ($product->is_virtual() || $product->is_downloadable()) ? 'digital' : 'physical';
    }

    /* -----------------------------------------------------------------
     | Status maps (WooCommerce -> FluentCart)
     * ----------------------------------------------------------------- */

    /**
     * Map a WooCommerce order status (without the 'wc-' prefix) to a FluentCart
     * order status.
     */
    public static function orderStatus($wcStatus)
    {
        $maps = [
            'completed'  => Status::ORDER_COMPLETED,
            'processing' => Status::ORDER_PROCESSING,
            'on-hold'    => Status::ORDER_ON_HOLD,
            'pending'    => Status::ORDER_ON_HOLD,
            'cancelled'  => Status::ORDER_CANCELED,
            'refunded'   => Status::ORDER_CANCELED,
            'failed'     => Status::ORDER_FAILED,
        ];

        return $maps[$wcStatus] ?? Status::ORDER_ON_HOLD;
    }

    /**
     * Derive a FluentCart payment status from the WC order status and how much
     * of it has been refunded.
     *
     * @param \WC_Order $order
     */
    public static function paymentStatus($order)
    {
        $status        = $order->get_status(); // no 'wc-' prefix from get_status()
        $total         = self::toCents($order->get_total(), $order->get_currency());
        $totalRefunded = self::toCents($order->get_total_refunded(), $order->get_currency());

        if ($totalRefunded > 0 && $total > 0) {
            return $totalRefunded >= $total
                ? Status::PAYMENT_REFUNDED
                : Status::PAYMENT_PARTIALLY_REFUNDED;
        }

        if ($status === 'refunded') {
            return Status::PAYMENT_REFUNDED;
        }

        if (in_array($status, ['completed', 'processing'], true)) {
            return Status::PAYMENT_PAID;
        }

        if (in_array($status, ['on-hold', 'pending'], true)) {
            return Status::PAYMENT_PENDING;
        }

        return Status::PAYMENT_FAILED;
    }

    /**
     * Map a WooCommerce Subscriptions status to a FluentCart subscription status.
     */
    public static function subscriptionStatus($wcStatus, $endDate = '', $trialEndDate = '')
    {
        $maps = [
            'active'         => Status::SUBSCRIPTION_ACTIVE,
            'on-hold'        => Status::SUBSCRIPTION_PAUSED,
            'pending'        => Status::SUBSCRIPTION_PENDING,
            // Canceled-with-future-dates is FluentCart's own "paid through the
            // period" shape (renewal engine skips canceled), so pending-cancel
            // keeps its remaining paid period via next_billing_date, not 'expiring'
            // — the store-managed due scan would re-bill an 'expiring' sub.
            'pending-cancel' => Status::SUBSCRIPTION_CANCELED,
            'cancelled'      => Status::SUBSCRIPTION_CANCELED,
            'expired'        => Status::SUBSCRIPTION_EXPIRED,
            // Legacy (pre-WCS 2.0) status for a subscription superseded by a
            // switch/upgrade — it no longer bills, so canceled, not pending.
            'switched'       => Status::SUBSCRIPTION_CANCELED,
        ];

        $status = $maps[$wcStatus] ?? Status::SUBSCRIPTION_PENDING;

        // Mirror EDD: an otherwise-active subscription whose end date has passed
        // is really expired (WC may leave it 'active' until a cron run).
        if ($status === Status::SUBSCRIPTION_ACTIVE && $endDate && strtotime($endDate) && strtotime($endDate) < time()) {
            return Status::SUBSCRIPTION_EXPIRED;
        }

        // WC has no 'trialing' status — an in-trial subscription is 'active' with
        // a future trial_end. FluentCart's renewal readiness routes trialing subs
        // down a dedicated branch, so the distinction must survive migration.
        if ($status === Status::SUBSCRIPTION_ACTIVE && $trialEndDate && strtotime($trialEndDate) && strtotime($trialEndDate) > time()) {
            return Status::SUBSCRIPTION_TRIALING;
        }

        return $status;
    }

    /**
     * Map a WooCommerce Subscriptions billing period (+ interval multiplier) to a
     * FluentCart repeat_interval slug. FluentCart supports daily/weekly/monthly/
     * quarterly/half_yearly/yearly, so common month multiples collapse to the
     * named slug and everything else collapses to its base period.
     *
     * The slug alone cannot express "every 2 weeks" — for subscription rows the
     * true cadence (interval count + calendar anchor) is written to
     * config.billing_schedule, which FluentCart's renewal engine reads via
     * SubscriptionHelper::getBillingSchedule() and applies over this slug.
     */
    public static function repeatInterval($period, $interval = 1)
    {
        $period   = (string) $period;
        $interval = max(1, (int) $interval);

        if ($period === 'month') {
            if ($interval === 3) {
                return 'quarterly';
            }
            if ($interval === 6) {
                return 'half_yearly';
            }
        }

        $maps = [
            'day'   => 'daily',
            'week'  => 'weekly',
            'month' => 'monthly',
            'year'  => 'yearly',
        ];

        if (!isset($maps[$period])) {
            return 'monthly';
        }

        return $maps[$period];
    }

    /**
     * Map a WooCommerce payment gateway id to the FluentCart payment-method slug.
     * Unknown gateways pass through unchanged; empty falls back to offline.
     */
    public static function gatewaySlug($wcGateway)
    {
        $wcGateway = (string) $wcGateway;
        if ($wcGateway === '') {
            return 'offline_payment';
        }

        // WooPayments is Stripe underneath; its cards reach FluentCart's Stripe through a Stripe card copy.
        if (strpos($wcGateway, 'stripe') === 0 || strpos($wcGateway, 'woocommerce_payments') === 0) {
            return 'stripe';
        }
        if (strpos($wcGateway, 'ppcp') === 0 || strpos($wcGateway, 'paypal') === 0) {
            return 'paypal';
        }

        $maps = [
            'cod'       => 'offline_payment',
            'cheque'    => 'offline_payment',
            'bacs'      => 'offline_payment',
            'paystack'  => 'paystack',
            'airwallex' => 'airwallex',
        ];

        return $maps[$wcGateway] ?? $wcGateway;
    }

    /**
     * Resolve the FluentCart order mode (test|live) for a WooCommerce order.
     *
     * The mode a gateway saved on the order decides (savedOrderMode()). An order
     * without one is imported as live when the admin chose that, else it takes the
     * CURRENT gateway setting: a guess, since the setting may have been flipped
     * after the order, or on a staging copy of the shop.
     *
     * Getting it wrong is not cosmetic. FluentCart selects its API keys by
     * order mode, so a test-mode order imported as live cannot be charged at
     * all — the renewal dies with "no Stripe live secret key is configured for
     * this store", and the saved card is unreachable.
     *
     * Gateways with no test/live concept (offline, cheque, BACS) and any
     * gateway we don't recognise take the source shop's mode (sourceStoreMode()).
     * FluentCart's own order mode is never read: the data comes from another
     * store, and FluentCart is often in test mode on purpose during a migration.
     *
     * @param \WC_Order $order
     * @return string One of Status::ORDER_MODE_TEST | Status::ORDER_MODE_LIVE
     */
    public static function orderMode($order)
    {
        $gateway = (string) $order->get_payment_method();
        $mode    = self::savedOrderMode($order, $gateway);

        if ($mode === null) {
            $mode = self::importsUnmarkedAsLive()
                ? Status::ORDER_MODE_LIVE
                : (self::gatewayMode($gateway) ?: self::sourceStoreMode());
        }

        return apply_filters('fluentcart_migrator_woo_order_mode', $mode, [
            'order'   => $order,
            'gateway' => $gateway,
        ]);
    }

    /**
     * Admin's choice for orders no gateway saved a mode on: import them as live
     * instead of guessing from the current gateway settings.
     *
     * @return bool
     */
    public static function importsUnmarkedAsLive()
    {
        return get_option(self::UNMARKED_AS_LIVE_OPTION) === 'yes';
    }

    public static function setImportsUnmarkedAsLive($asLive)
    {
        if ($asLive) {
            update_option(self::UNMARKED_AS_LIVE_OPTION, 'yes', false);
        } else {
            delete_option(self::UNMARKED_AS_LIVE_OPTION);
        }
    }

    /**
     * Gateways whose current setting is test. Disabled ones count: their orders
     * still take that setting in orderMode().
     *
     * @return string[] Display names.
     */
    public static function testModeGateways()
    {
        $modes = [
            ['WooPayments', self::gatewayMode('woocommerce_payments')],
            ['Stripe', self::officialStripeMode()],
            ['Stripe (Payment Plugins)', self::paymentPluginsStripeMode()],
            ['PayPal', self::gatewayMode('ppcp')],
            ['PayPal Standard', self::gatewayMode('paypal')],
        ];

        $names = [];
        foreach ($modes as list($name, $mode)) {
            if ($mode === Status::ORDER_MODE_TEST) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Mode saved on the order at payment time. The order's own gateway is read
     * first, then the others: a buyer can try PayPal and then pay by bank transfer.
     *
     * @param \WC_Order $order
     * @return string|null
     */
    private static function savedOrderMode($order, $gateway)
    {
        $keys = [
            'woocommerce_payments' => ['_wcpay_mode'],              // prod|test
            'ppcp'                 => ['_ppcp_paypal_payment_mode'], // live|sandbox
            // Payment Plugins saves live|test. The official plugin saves no mode, but a
            // Checkout Session id carries it (cs_live_...|cs_test_...).
            'stripe'               => ['_wc_stripe_mode', '_stripe_checkout_session_id'],
        ];

        foreach ($keys as $prefix => $gatewayKeys) {
            if (strpos($gateway, $prefix) === 0) {
                $keys = [$prefix => $gatewayKeys] + $keys;
                break;
            }
        }

        foreach (array_merge(...array_values($keys)) as $key) {
            $mode = self::modeFromValue($order->get_meta($key));
            if ($mode) {
                return $mode;
            }
        }

        return null;
    }

    /**
     * Mode of the WooCommerce shop being migrated: live, unless every enabled
     * WooPayments/Stripe/PayPal gateway it has is in test mode (a demo or
     * development shop).
     *
     * @return string One of Status::ORDER_MODE_TEST | Status::ORDER_MODE_LIVE
     */
    public static function sourceStoreMode()
    {
        $enabledOptions = [
            'woocommerce_payments' => 'woocommerce_woocommerce_payments_settings',
            'stripe'               => 'woocommerce_stripe_settings',
            'ppcp'                 => 'woocommerce_ppcp-gateway_settings',
            'paypal'               => 'woocommerce_paypal_settings',
        ];

        $modes = [];

        foreach ($enabledOptions as $gateway => $option) {
            $settings = get_option($option, null);

            if (is_array($settings) && array_key_exists('enabled', $settings) && !self::isOn($settings['enabled'])) {
                continue;
            }

            $modes[] = $gateway === 'stripe' ? self::officialStripeMode() : self::gatewayMode($gateway);
        }

        if (self::paymentPluginsStripeEnabled()) {
            $modes[] = self::paymentPluginsStripeMode();
        }

        if (in_array(Status::ORDER_MODE_LIVE, $modes, true)) {
            return Status::ORDER_MODE_LIVE;
        }

        return in_array(Status::ORDER_MODE_TEST, $modes, true) ? Status::ORDER_MODE_TEST : Status::ORDER_MODE_LIVE;
    }

    /**
     * @return string|null Null for a gateway with no test/live setting we can read.
     */
    private static function gatewayMode($gateway)
    {
        if (strpos($gateway, 'stripe') === 0) {
            if (in_array($gateway, self::PAYMENT_PLUGINS_STRIPE_GATEWAYS, true)) {
                return self::paymentPluginsStripeMode();
            }

            $mode = self::officialStripeMode();

            return !$mode && in_array($gateway, self::SHARED_STRIPE_GATEWAYS, true) ? self::paymentPluginsStripeMode() : $mode;
        }

        if (strpos($gateway, 'woocommerce_payments') === 0) {
            return self::wooPaymentsMode();
        }

        if (strpos($gateway, 'ppcp') === 0) {
            return self::ppcpMode();
        }

        if (strpos($gateway, 'paypal') === 0) {
            return self::modeFromFlag('woocommerce_paypal_settings', 'testmode');
        }

        return null;
    }

    /**
     * @return string|null
     */
    private static function officialStripeMode()
    {
        return self::modeFromFlag('woocommerce_stripe_settings', 'testmode');
    }

    /**
     * Cards (stripe_cc) are on until saved as off. A shared id counts when on: the
     * official plugin writes the same option, so its "off" says nothing here.
     *
     * @return bool
     */
    private static function paymentPluginsStripeEnabled()
    {
        $cards = get_option('woocommerce_stripe_cc_settings', null);
        if (!is_array($cards) || !array_key_exists('enabled', $cards)) {
            return true;
        }

        foreach (array_merge(self::PAYMENT_PLUGINS_STRIPE_GATEWAYS, self::SHARED_STRIPE_GATEWAYS) as $gateway) {
            $settings = get_option('woocommerce_' . $gateway . '_settings', null);

            if (is_array($settings) && isset($settings['enabled']) && self::isOn($settings['enabled'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Payment Plugins for Stripe keeps the store mode in its own settings.
     *
     * @return string|null
     */
    private static function paymentPluginsStripeMode()
    {
        $settings = get_option('woocommerce_stripe_api_settings', null);

        return self::modeFromValue(is_array($settings) && isset($settings['mode']) ? $settings['mode'] : '');
    }

    /**
     * WooPayments account mode, as WC_Payments' Mode class reads it (a sandbox
     * onboarding forces test).
     *
     * @return string|null
     */
    private static function wooPaymentsMode()
    {
        if (in_array(get_option('wcpay_onboarding_test_mode', 'no'), ['yes', '1'], true)) {
            return Status::ORDER_MODE_TEST;
        }

        return self::modeFromFlag('woocommerce_woocommerce_payments_settings', 'test_mode');
    }

    /**
     * @return string|null
     */
    private static function modeFromValue($value)
    {
        if (!is_string($value)) {
            return null;
        }

        if ($value === 'live' || $value === 'prod' || strpos($value, 'cs_live_') === 0) {
            return Status::ORDER_MODE_LIVE;
        }

        if ($value === 'test' || $value === 'sandbox' || strpos($value, 'cs_test_') === 0) {
            return Status::ORDER_MODE_TEST;
        }

        return null;
    }

    /**
     * PayPal Payments 4.x keeps the connected account in data-common; older
     * versions store a boolean sandbox_on, not 'yes'/'no'.
     *
     * @return string|null
     */
    private static function ppcpMode()
    {
        $common = get_option('woocommerce-ppcp-data-common', null);

        if (is_array($common)) {
            // Disconnected: sandbox_on left over from before 4.x no longer describes any account.
            if (empty($common['merchant_id']) || empty($common['client_id']) || !array_key_exists('sandbox_merchant', $common)) {
                return null;
            }

            return self::isOn($common['sandbox_merchant']) ? Status::ORDER_MODE_TEST : Status::ORDER_MODE_LIVE;
        }

        return self::modeFromFlag('woocommerce-ppcp-settings', 'sandbox_on');
    }

    /**
     * Read a sandbox/test flag out of a WooCommerce gateway settings option.
     * Returns null when the option or key is missing, so the caller can fall
     * back rather than assume live for a gateway that was never configured.
     *
     * @return string|null
     */
    private static function modeFromFlag($option, $key)
    {
        $settings = get_option($option, null);

        if (!is_array($settings) || !array_key_exists($key, $settings)) {
            return null;
        }

        return self::isOn($settings[$key]) ? Status::ORDER_MODE_TEST : Status::ORDER_MODE_LIVE;
    }

    /**
     * 'yes' (classic Stripe/PayPal) or true/1 (PayPal Payments).
     *
     * @return bool
     */
    private static function isOn($flag)
    {
        return $flag === 'yes' || $flag === true || $flag === 1 || $flag === '1';
    }

    /* -----------------------------------------------------------------
     | Coupons
     * ----------------------------------------------------------------- */

    /**
     * Resolve a FluentCart coupon id from a code (0 when not migrated/unknown).
     */
    public static function couponIdByCode($code)
    {
        static $cache = [];

        $code = (string) $code;
        if ($code === '') {
            return 0;
        }

        if (!array_key_exists($code, $cache)) {
            $coupon = fluentCart('db')->table('fct_coupons')->where('code', $code)->first();
            $cache[$code] = $coupon ? (int) $coupon->id : 0;
        }

        return $cache[$code];
    }
}
