<?php

namespace FluentCartMigrator\Classes\WooCommerce;

/**
 * Old → new Stripe PaymentMethod ids from the mapping CSV Stripe hands over after
 * copying WooPayments cards into the merchant's own Stripe account. Customer ids
 * survive the copy; PaymentMethod ids do not, so a WooPayments subscription can
 * only be auto-charged once its saved card is found here.
 */
class StripeCardMap
{
    const OPTION = '__fluent_cart_migrator_woo_stripe_card_map';

    // Stripe's export header first; old_pm/new_pm for a hand-made file.
    const HEADERS = [
        ['source_id_old', 'source_id_new'],
        ['old_pm', 'new_pm'],
    ];

    private static $map = null;

    /**
     * @return string New PaymentMethod id, or '' when the card was not copied.
     */
    public static function newId($oldId)
    {
        if (self::$map === null) {
            $stored    = get_option(self::OPTION, []);
            self::$map = is_array($stored) ? $stored : [];
        }

        return isset(self::$map[$oldId]) ? (string) self::$map[$oldId] : '';
    }

    /**
     * @return array{count:int}
     */
    public static function status()
    {
        $stored = get_option(self::OPTION, []);

        return ['count' => is_array($stored) ? count($stored) : 0];
    }

    /**
     * Parse the CSV and replace the stored map. Rows that are not a pm_ → pm_
     * pair (blank lines, other object types) are skipped and counted.
     *
     * @return array{count:int,skipped:int}|\WP_Error
     */
    public static function import($file)
    {
        $handle = (is_string($file) && is_readable($file)) ? fopen($file, 'r') : false;
        if (!$handle) {
            return new \WP_Error('unreadable_file', __('The uploaded file could not be read.', 'fluent-cart-migrator'), ['status' => 400]);
        }

        $header = fgetcsv($handle);
        $header = is_array($header) ? array_map(function ($cell) {
            return strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $cell)));
        }, $header) : [];

        $oldCol = $newCol = false;
        foreach (self::HEADERS as $pair) {
            $oldCol = array_search($pair[0], $header, true);
            $newCol = array_search($pair[1], $header, true);
            if ($oldCol !== false && $newCol !== false) {
                break;
            }
        }

        if ($oldCol === false || $newCol === false) {
            fclose($handle);
            return new \WP_Error('unknown_header', __('The CSV needs the columns source_id_old and source_id_new (or old_pm and new_pm).', 'fluent-cart-migrator'), ['status' => 400]);
        }

        $map     = [];
        $skipped = 0;
        while (($row = fgetcsv($handle)) !== false) {
            if ($row === [null]) {
                continue;
            }

            $old = trim((string) ($row[$oldCol] ?? ''));
            $new = trim((string) ($row[$newCol] ?? ''));

            if (!preg_match('/^pm_[A-Za-z0-9]+$/', $old) || !preg_match('/^pm_[A-Za-z0-9]+$/', $new)) {
                $skipped++;
                continue;
            }

            if (isset($map[$old]) && $map[$old] !== $new) {
                fclose($handle);
                /* translators: 1: Stripe PaymentMethod id */
                return new \WP_Error('conflicting_rows', sprintf(__('%1$s is mapped to two different new ids.', 'fluent-cart-migrator'), $old), ['status' => 400]);
            }

            $map[$old] = $new;
        }
        fclose($handle);

        if (!$map) {
            return new \WP_Error('no_rows', __('The CSV has no pm_ to pm_ rows.', 'fluent-cart-migrator'), ['status' => 400]);
        }

        update_option(self::OPTION, $map, false);
        self::$map = $map;

        return ['count' => count($map), 'skipped' => $skipped];
    }

    public static function clear()
    {
        delete_option(self::OPTION);
        self::$map = [];

        return self::status();
    }
}
