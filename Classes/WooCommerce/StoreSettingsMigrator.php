<?php

namespace FluentCartMigrator\Classes\WooCommerce;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode;

/**
 * Migrates WooCommerce store configuration into FluentCart store settings.
 *
 * migrate() is non-destructive: it only fills FluentCart keys that are currently empty, so it
 * never overwrites settings the store owner has already configured. Mirrors the
 * intent of the EDD source's store-settings migration, but reads WooCommerce
 * options and uses only FluentCart core (no EDD code is touched).
 */
class StoreSettingsMigrator
{
    public function migrate()
    {
        if (!function_exists('get_woocommerce_currency')) {
            return;
        }

        $existing = get_option('fluent_cart_store_settings', []);
        if (!is_array($existing)) {
            $existing = [];
        }

        // country option is "US" or "US:CA" (country:state)
        $country = (string) get_option('woocommerce_default_country', '');
        $state   = '';
        if (strpos($country, ':') !== false) {
            list($country, $state) = array_pad(explode(':', $country, 2), 2, '');
        }

        $candidates = [
            'store_name'        => get_option('blogname', ''),
            'store_address1'    => get_option('woocommerce_store_address', ''),
            'store_address2'    => get_option('woocommerce_store_address_2', ''),
            'store_city'        => get_option('woocommerce_store_city', ''),
            'store_postcode'    => get_option('woocommerce_store_postcode', ''),
            'store_country'     => $country,
            'store_state'       => $state,
            'currency'          => get_woocommerce_currency(),
            'currency_position' => $this->currencyPosition(get_option('woocommerce_currency_pos', '')),
            'decimal_separator' => get_option('woocommerce_price_decimal_sep', '.') === ',' ? 'comma' : 'dot',
        ];

        $toUpdate = [];
        foreach ($candidates as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (empty($existing[$key])) {
                $toUpdate[$key] = $value;
            }
        }

        if ($toUpdate) {
            (new StoreSettings())->save($toUpdate);
        }
    }

    /**
     * Turn on store-managed renewals with auto charge for migrated subscriptions.
     *
     * The setting is store-wide and also changes how gateway-billed subscriptions
     * renew and reactivate, so a store that already has any is left alone.
     *
     * @return string 'store_managed', 'has_automatic', or '' when there is nothing to change
     */
    public function setRenewalBilling()
    {
        // Absent before FluentCart 1.6.0; WP-CLI runs without the admin version check.
        if (!class_exists(SubscriptionManagementMode::class)) {
            return '';
        }

        $db = fluentCart('db');

        // A placeholder for a deleted subscription ("dummy") never renews.
        $hasMigrated = $db->table('fct_subscriptions')
            ->where('config', 'like', '%"wc_subscription_id"%')
            ->where('config', 'not like', '%"dummy"%')
            ->exists();
        if (!$hasMigrated) {
            return '';
        }

        $settings = new StoreSettings();
        if (
            $settings->get(SubscriptionManagementMode::SETTING_KEY) === SubscriptionManagementMode::STORE_MANAGED
            && $settings->get(SubscriptionManagementMode::SYSTEM_CHARGE_KEY) === 'yes'
        ) {
            return '';
        }

        // An EDD renewal placeholder is canceled with no gateway id. A live row can also
        // lack the id (Flutterwave), so the id alone does not decide.
        $hasGatewayBilled = $db->table('fct_subscriptions')
            ->where('collection_method', 'automatic')
            ->where(function ($query) {
                $query->where('vendor_subscription_id', '!=', '')
                    ->orWhere('status', '!=', 'canceled');
            })
            ->exists();
        if ($hasGatewayBilled) {
            return 'has_automatic';
        }

        $settings->save([
            SubscriptionManagementMode::SETTING_KEY       => SubscriptionManagementMode::STORE_MANAGED,
            SubscriptionManagementMode::SYSTEM_CHARGE_KEY => 'yes',
        ]);

        return 'store_managed';
    }

    /**
     * WooCommerce uses left/right(+_space); FluentCart uses before/after.
     */
    private function currencyPosition($wcPos)
    {
        if ($wcPos === '') {
            return '';
        }

        return in_array($wcPos, ['right', 'right_space'], true) ? 'after' : 'before';
    }
}
