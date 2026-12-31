<?php

namespace FluentCartMigrator\Classes\WooCommerce;

use FluentCart\App\Helpers\Status;
use FluentCart\Framework\Support\Arr;
use FluentCartMigrator\Classes\Dto\ActivityData;
use FluentCartMigrator\Classes\Dto\AddressData;
use FluentCartMigrator\Classes\Dto\AppliedCouponData;
use FluentCartMigrator\Classes\Dto\CustomerData;
use FluentCartMigrator\Classes\Dto\OrderData;
use FluentCartMigrator\Classes\Dto\OrderItemData;
use FluentCartMigrator\Classes\Dto\SubscriptionData;
use FluentCartMigrator\Classes\Dto\TaxRateData;
use FluentCartMigrator\Classes\Dto\TransactionData;
use FluentCartMigrator\Classes\Load\CustomerWriter;
use FluentCartMigrator\Classes\Load\OrderWriter;
use FluentCartMigrator\Classes\Support\BatchRuntime;
use FluentCartMigrator\Classes\Support\MigrationLog;

/**
 * WooCommerce order source: Extract + Transform only.
 *
 * Reads through the WooCommerce CRUD API (wc_get_orders / WC_Order, HPOS-safe),
 * maps each order to a normalized OrderData DTO (reconciled, cents-based,
 * FluentCart-status-mapped), and hands it to the shared OrderWriter, which owns
 * all FluentCart inserts, idempotency, validation and uuid generation. Nothing
 * here knows the FluentCart order schema.
 */
class OrderMigrator
{
    /**
     * Migrate one page of WooCommerce orders.
     *
     * @return array{processed:int,has_more:bool}
     */
    public function migratePage($page = 1, $perPage = 100)
    {
        $query = wc_get_orders([
            'limit'    => $perPage,
            'page'     => $page,
            'paginate' => true,
            'type'     => 'shop_order',
            'status'   => $this->migratableStatuses(),
            'orderby'  => 'ID',
            'order'    => 'ASC',
            'return'   => 'ids',
        ]);

        $ids     = $query->orders ?? [];
        $hasMore = $page < (int) ($query->max_num_pages ?? 1);

        // Orders in a status WooCommerce no longer registers (e.g. a custom
        // "delivered" status from a now-inactive plugin) are invisible to the
        // query above. Record them once so the report explains the gap.
        if ((int) $page === 1) {
            $this->logUnsupportedStatusOrders();
        }

        $writer    = new OrderWriter();
        $processed = 0;
        foreach ($ids as $orderId) {
            try {
                $result = $this->migrateOrder((int) $orderId, $writer);
            } catch (\Throwable $e) {
                $result = new \WP_Error(
                    'woo_order_exception',
                    sprintf('Order #%d failed: %s', (int) $orderId, $e->getMessage()),
                    ['exception' => get_class($e)]
                );
            }

            if (is_wp_error($result)) {
                $this->logFailed((int) $orderId, $result);
            }

            if (++$processed % 25 === 0) {
                BatchRuntime::freeMemory();
            }
        }

        return [
            'processed' => count($ids),
            'has_more'  => $hasMore,
        ];
    }

    /**
     * Transform one WC order to an OrderData and write it.
     *
     * @return int|\WP_Error created order id
     */
    public function migrateOrder($wcOrderId, OrderWriter $writer = null)
    {
        $writer = $writer ?: new OrderWriter();

        $order = wc_get_order($wcOrderId);
        if (!$order || !($order instanceof \WC_Order)) {
            return new \WP_Error('woo_no_order', 'WooCommerce order not found: ' . $wcOrderId);
        }

        $currency  = $order->get_currency();
        $createdAt = MigratorHelper::date($order->get_date_created());

        $customer = CustomerWriter::findOrCreate($this->buildCustomer($order, $createdAt));
        if (is_wp_error($customer)) {
            return $this->withOrderContext($customer, $order);
        }

        $items = $this->buildItems($order, $currency, $createdAt, $this->refundedPerItem($order, $currency));
        if (!$items) {
            return $this->withOrderContext(
                new \WP_Error('woo_empty_order', 'Order #' . $wcOrderId . ' has no migratable line items.'),
                $order
            );
        }

        // --- Totals (derived from items, reconciled to the WC order total) ---
        $subtotal       = array_sum(array_map(function ($i) { return $i->subtotal; }, $items));
        $couponDiscount = array_sum(array_map(function ($i) { return $i->discountTotal; }, $items));
        // WC get_total_tax() = cart tax + shipping tax. FluentCart stores cart tax
        // in tax_total and shipping tax in shipping_tax as *separate* additive
        // components (Order::… tax_total + shipping_tax), so use cart tax only
        // here — otherwise shipping tax is counted twice on shipping-taxed stores.
        $taxTotal       = MigratorHelper::toCents($order->get_cart_tax(), $currency);
        $shippingTotal  = MigratorHelper::toCents($order->get_shipping_total(), $currency);
        $shippingTax    = MigratorHelper::toCents($order->get_shipping_tax(), $currency);
        $feeTotal       = $this->feeTotal($order, $currency);
        $orderTotal     = MigratorHelper::toCents($order->get_total(), $currency);

        $components     = $subtotal + $taxTotal + $shippingTax + $shippingTotal + $feeTotal - $couponDiscount;
        $diff           = $components - $orderTotal;
        $manualDiscount = 0;
        if ($diff > 0) {
            $manualDiscount = $diff;
        } elseif ($diff < 0) {
            $feeTotal += -$diff; // WC total exceeds our components: absorb as a fee
        }

        $paymentStatus = MigratorHelper::paymentStatus($order);
        $isPaid        = in_array($paymentStatus, [
            Status::PAYMENT_PAID,
            Status::PAYMENT_REFUNDED,
            Status::PAYMENT_PARTIALLY_REFUNDED,
        ], true);
        $totalPaid   = $isPaid ? $orderTotal : 0;
        $totalRefund = min(MigratorHelper::toCents($order->get_total_refunded(), $currency), $totalPaid);

        // If the refund wasn't allocated per line item by WooCommerce, spread
        // the order-level refund across items proportionally to their line total.
        if ($totalRefund > 0 && array_sum(array_map(function ($i) { return $i->refundTotal; }, $items)) === 0) {
            $base = array_sum(array_map(function ($i) { return $i->lineTotal; }, $items));
            if ($base > 0) {
                foreach ($items as $item) {
                    if ($item->lineTotal <= 0) {
                        continue;
                    }
                    $item->refundTotal = min(
                        (int) round(($item->lineTotal / $base) * $totalRefund),
                        $item->lineTotal
                    );
                }
            }
        }

        $orderType   = $this->resolveOrderType($order);
        $completedAt = $order->get_date_completed() ? MigratorHelper::date($order->get_date_completed()) : null;
        $modifiedAt  = MigratorHelper::date($order->get_date_modified());
        // Resolved once and threaded through the transactions, so an order can
        // never disagree with its own charge about which account it belongs to.
        $mode        = MigratorHelper::orderMode($order);

        $data                      = new OrderData();
        $data->id                  = $wcOrderId;
        $data->status              = MigratorHelper::orderStatus($order->get_status());
        $data->parentId            = (int) $order->get_parent_id();
        $data->receiptNumber       = $wcOrderId;
        $data->invoiceNo           = $this->invoiceNo($order, $wcOrderId);
        $data->fulfillmentType     = $this->orderFulfillmentType($items);
        $data->shippingStatus      = $this->shippingStatus($order, $data->fulfillmentType);
        $data->type                = $orderType;
        $data->mode                = $mode;
        $data->customerId          = (int) $customer->id;
        $data->paymentMethod       = MigratorHelper::gatewaySlug($order->get_payment_method());
        $data->paymentStatus       = $paymentStatus;
        $data->paymentMethodTitle  = $order->get_payment_method_title() ?: ucfirst($order->get_payment_method() ?: 'Offline Payment');
        $data->currency            = $currency;
        $data->subtotal            = $subtotal;
        $data->manualDiscountTotal = $manualDiscount;
        $data->couponDiscountTotal = $couponDiscount;
        $data->shippingTax         = $shippingTax;
        $data->shippingTotal       = $shippingTotal;
        $data->feeTotal            = $feeTotal;
        $data->taxTotal            = $taxTotal;
        // FluentCart tax_behavior: 0 = none, 1 = exclusive, 2 = inclusive.
        $pricesIncludeTax          = function_exists('wc_prices_include_tax') && wc_prices_include_tax();
        $data->taxBehavior         = $taxTotal > 0 ? ($pricesIncludeTax ? 2 : 1) : 0;
        $data->totalAmount         = $orderTotal;
        $data->totalPaid           = $totalPaid;
        $data->totalRefund         = $totalRefund;
        $data->note                = (string) $order->get_customer_note();
        $data->ipAddress           = (string) $order->get_customer_ip_address();
        $data->completedAt         = $completedAt;
        $data->refundedAt          = $totalRefund > 0 ? $modifiedAt : null;
        $data->config              = ['migrated_from' => 'woocommerce'];
        $data->createdAt           = $createdAt;
        $data->updatedAt           = $modifiedAt;

        $data->items   = $items;
        $data->addresses = $this->buildAddresses($order, $createdAt);
        $data->coupons   = $this->buildCoupons($order, $currency, $createdAt);
        $data->taxRates  = $this->buildTaxRates($order, $currency, $createdAt);
        $data->activities = $this->buildActivities($order, $wcOrderId);

        // Subscriptions: parent orders create them; renewal orders link to one
        // (or, if the parent subscription is missing, get a dummy so the renewal
        // transaction still attaches to a subscription — mirrors the EDD source).
        if ($orderType === Status::ORDER_TYPE_SUBSCRIPTION) {
            $data->subscriptions = $this->buildSubscriptions($order, $wcOrderId, $currency, $createdAt);
        } elseif ($orderType === Status::ORDER_TYPE_RENEWAL) {
            $sourceSubIds = $this->renewalSubscriptionIds($order);
            $linked       = $this->findRenewalSubscription($wcOrderId, $sourceSubIds);
            if ($linked) {
                $data->linkedSubscriptionId = $linked['id'];
                // Stamp the parent (subscription's first) order id so the shared
                // recountSubscriptions/fixReactivations can attribute this renewal
                // to its subscription — WC renewal orders have no WP post parent.
                $data->parentId = $linked['parent_order_id'];
            } elseif ($wcSub = $this->parentlessSourceSubscription($sourceSubIds)) {
                // The source subscription exists but has no parent order to be
                // migrated under, so its first renewal order carries it. Core
                // reads a subscription's parent order as the subscription type;
                // the trial is already spent, or core would apply it on payment.
                $subscription = $this->buildSubscription($wcSub, $order, $currency, $createdAt);
                $subscription->trialDays = 0;
                $subscription->config['wc_no_parent'] = true;
                $data->subscriptions = [$subscription];
                $data->type          = Status::ORDER_TYPE_SUBSCRIPTION;
            } else {
                // No migrated parent (and no prior placeholder): create a single
                // dummy keyed by the source subscription id, so every later
                // renewal of the same deleted subscription links to this one
                // instead of spawning its own.
                $dummy = $this->buildDummySubscription($order, $currency, $createdAt, reset($sourceSubIds) ?: 0);
                if ($dummy) {
                    $data->subscriptions = [$dummy];
                }
            }
        }

        $data->transactions = [$this->buildCharge($order, $data->type, $totalPaid, $currency, $createdAt, $mode)];
        $data->refunds      = $this->buildRefunds($order, $data->type, $currency, $mode);

        // Best-effort switch/upgrade marker (WC Subscriptions only). Record the
        // related subscription ids so the upgrade/downgrade chain isn't entirely
        // lost (mirrors EDD's upgraded_from/to intent). UNVERIFIED — needs the
        // WC Subscriptions switching feature.
        if (function_exists('wcs_order_contains_switch') && wcs_order_contains_switch($order)) {
            $data->config['contains_switch'] = true;
            if (function_exists('wcs_get_subscriptions_for_switch_order')) {
                $switchedIds = array_values(array_map('intval', array_keys(wcs_get_subscriptions_for_switch_order($order))));
                if ($switchedIds) {
                    $data->config['switched_subscription_ids'] = $switchedIds;
                }
            }
        }

        $result = $writer->write($data);
        if (is_wp_error($result)) {
            return $this->withOrderContext($result, $order);
        }

        return $result['order_id'];
    }

    /**
     * Attach the order facts the skip report shows (number, status, date,
     * total, email, edit link) to a WP_Error so logFailed() doesn't have to
     * reload the order.
     */
    private function withOrderContext(\WP_Error $error, $order)
    {
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];
        $data['context'] = $this->orderContext($order);
        $error->add_data($data);

        return $error;
    }

    /**
     * @param \WC_Order|\WC_Abstract_Order $order
     * @return array<string,string>
     */
    private function orderContext($order)
    {
        $date = $order->get_date_created();

        return [
            'number'   => (string) $order->get_order_number(),
            'status'   => (string) $order->get_status(),
            'date'     => $date ? $date->date('Y-m-d') : '',
            'total'    => (string) $order->get_total(),
            'currency' => (string) $order->get_currency(),
            'email'    => (string) $order->get_billing_email(),
            'name'     => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'url'      => method_exists($order, 'get_edit_order_url') ? (string) $order->get_edit_order_url() : '',
        ];
    }

    /* -----------------------------------------------------------------
     | Transform helpers
     * ----------------------------------------------------------------- */

    private function buildCustomer($order, $createdAt)
    {
        $email  = $order->get_billing_email();
        $userId = (int) $order->get_customer_id();
        if (!$email && $userId) {
            $user  = get_user_by('id', $userId);
            $email = $user ? $user->user_email : '';
        }

        return CustomerData::make([
            'userId'    => $userId ?: null,
            'email'     => $email,
            'firstName' => $order->get_billing_first_name(),
            'lastName'  => $order->get_billing_last_name(),
            'country'   => $order->get_billing_country(),
            'city'      => $order->get_billing_city(),
            'state'     => $order->get_billing_state(),
            'postcode'  => $order->get_billing_postcode(),
            'createdAt' => $createdAt,
            'updatedAt' => current_time('mysql'),
            'addresses' => $this->buildCustomerAddresses($order, $email, $createdAt),
        ]);
    }

    /**
     * Address-book rows for the customer, seeded from the order (the writer
     * only inserts these when it creates the customer, so the customer's first
     * migrated order wins). Billing carries the phone the order addresses only
     * keep in meta.
     *
     * @return array<int,array<string,mixed>>
     */
    private function buildCustomerAddresses($order, $email, $createdAt)
    {
        $addresses = [];

        if ($order->get_billing_address_1() || $order->get_billing_city()) {
            $addresses[] = [
                'is_primary' => 1,
                'type'       => 'billing',
                'name'       => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'address_1'  => $order->get_billing_address_1(),
                'address_2'  => $order->get_billing_address_2(),
                'city'       => $order->get_billing_city(),
                'state'      => $order->get_billing_state(),
                'phone'      => $order->get_billing_phone(),
                'email'      => $email,
                'postcode'   => $order->get_billing_postcode(),
                'country'    => $order->get_billing_country(),
                'created_at' => $createdAt,
            ];
        }

        if ($order->has_shipping_address() && $order->get_shipping_address_1()) {
            $addresses[] = [
                'is_primary' => 0,
                'type'       => 'shipping',
                'name'       => trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()),
                'address_1'  => $order->get_shipping_address_1(),
                'address_2'  => $order->get_shipping_address_2(),
                'city'       => $order->get_shipping_city(),
                'state'      => $order->get_shipping_state(),
                'phone'      => method_exists($order, 'get_shipping_phone') ? $order->get_shipping_phone() : '',
                'postcode'   => $order->get_shipping_postcode(),
                'country'    => $order->get_shipping_country(),
                'created_at' => $createdAt,
            ];
        }

        return $addresses;
    }

    /**
     * @return OrderItemData[]
     */
    private function buildItems($order, $currency, $createdAt, array $refundMap = [])
    {
        $items     = [];
        $cartIndex = 0;

        foreach ($order->get_items() as $lineItem) {
            $cartIndex++;
            /** @var \WC_Order_Item_Product $lineItem */
            $quantity = max(1, (int) $lineItem->get_quantity());

            $subtotal      = MigratorHelper::toCents($lineItem->get_subtotal(), $currency);
            $lineTotal     = MigratorHelper::toCents($lineItem->get_total(), $currency);
            $discountTotal = max(0, $subtotal - $lineTotal);
            $taxAmount     = MigratorHelper::toCents($lineItem->get_total_tax(), $currency);
            $unitPrice     = $quantity > 0 ? intdiv($subtotal, $quantity) : $subtotal;

            $map            = $this->mapProduct((int) $lineItem->get_product_id(), (int) $lineItem->get_variation_id());
            $product        = $lineItem->get_product();
            $fulfillment    = $product ? MigratorHelper::fulfillmentType($product) : 'physical';
            $isSubscription = $product && $this->isSubscriptionProduct($product);

            $items[] = OrderItemData::make([
                'postId'         => $map['post_id'],
                'fulfillmentType' => $fulfillment,
                'paymentType'    => $isSubscription ? 'subscription' : 'onetime',
                'postTitle'      => $map['post_title'] ?: $lineItem->get_name(),
                'title'          => $map['title'],
                'objectId'       => $map['variation_id'],
                'quantity'       => $quantity,
                'unitPrice'      => $unitPrice,
                'subtotal'       => $subtotal,
                'taxAmount'      => $taxAmount,
                'discountTotal'  => $discountTotal,
                'lineTotal'      => $subtotal - $discountTotal,
                'refundTotal'    => (int) ($refundMap[(int) $lineItem->get_id()] ?? 0),
                'otherInfo'      => ['payment_type' => $isSubscription ? 'subscription' : 'onetime'],
                'cartIndex'      => $cartIndex,
                'createdAt'      => $createdAt,
                'updatedAt'      => $createdAt,
            ]);
        }

        return $items;
    }

    /**
     * Sum the per-line refunded amount (incl. tax) keyed by the original WC
     * order item id, from each refund's line items (_refunded_item_id).
     *
     * @return array<int,int> wcOrderItemId => refundedCents
     */
    private function refundedPerItem($order, $currency)
    {
        $map = [];
        foreach ($order->get_refunds() as $refund) {
            foreach ($refund->get_items() as $refItem) {
                $origId = (int) $refItem->get_meta('_refunded_item_id');
                if (!$origId) {
                    continue;
                }
                $amount = abs(MigratorHelper::toCents($refItem->get_total(), $currency))
                    + abs(MigratorHelper::toCents($refItem->get_total_tax(), $currency));
                if (!$amount) {
                    continue;
                }
                $map[$origId] = ($map[$origId] ?? 0) + $amount;
            }
        }
        return $map;
    }

    private function buildCharge($order, $orderType, $totalPaid, $currency, $createdAt, $mode)
    {
        $method = MigratorHelper::gatewaySlug($order->get_payment_method());

        return TransactionData::make([
            'orderType'         => $orderType,
            'transactionType'   => Status::TRANSACTION_TYPE_CHARGE,
            'vendorChargeId'    => (string) $order->get_transaction_id(),
            'paymentMethod'     => $method,
            'paymentMethodType' => $method === 'stripe' ? 'card' : '',
            'paymentMode'       => $mode,
            'status'            => $totalPaid > 0 ? Status::TRANSACTION_SUCCEEDED : Status::TRANSACTION_PENDING,
            'currency'          => $currency,
            'total'             => $totalPaid,
            'meta'              => ['fallback' => 1],
            'createdAt'         => $createdAt,
            'updatedAt'         => current_time('mysql'),
        ]);
    }

    /**
     * @return TransactionData[]
     */
    private function buildRefunds($order, $orderType, $currency, $mode)
    {
        $refunds = [];
        foreach ($order->get_refunds() as $refund) {
            $amount = MigratorHelper::toCents($refund->get_amount(), $currency);
            if (!$amount) {
                continue;
            }
            $refunds[] = TransactionData::make([
                'orderType'       => $orderType,
                'transactionType' => Status::TRANSACTION_TYPE_REFUND,
                'paymentMethod'   => MigratorHelper::gatewaySlug($order->get_payment_method()),
                'paymentMode'     => $mode,
                'status'          => Status::TRANSACTION_REFUNDED,
                'currency'        => $currency,
                'total'           => $amount,
                'createdAt'       => MigratorHelper::date($refund->get_date_created()),
                'updatedAt'       => current_time('mysql'),
            ]);
        }
        return $refunds;
    }

    /**
     * @return AddressData[]
     */
    private function buildAddresses($order, $createdAt)
    {
        return [
            AddressData::make([
                'type'      => 'billing',
                'name'      => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'address1'  => $order->get_billing_address_1(),
                'address2'  => $order->get_billing_address_2(),
                'city'      => $order->get_billing_city(),
                'state'     => $order->get_billing_state(),
                'postcode'  => $order->get_billing_postcode(),
                'country'   => $order->get_billing_country(),
                'meta'      => array_filter([
                    'company_name' => $order->get_billing_company(),
                    'phone'        => $order->get_billing_phone(),
                    'email'        => $order->get_billing_email(),
                ]),
                'createdAt' => $createdAt,
                'updatedAt' => $createdAt,
            ]),
            AddressData::make([
                'type'      => 'shipping',
                'name'      => trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()),
                'address1'  => $order->get_shipping_address_1(),
                'address2'  => $order->get_shipping_address_2(),
                'city'      => $order->get_shipping_city(),
                'state'     => $order->get_shipping_state(),
                'postcode'  => $order->get_shipping_postcode(),
                'country'   => $order->get_shipping_country(),
                'meta'      => array_filter(['company_name' => $order->get_shipping_company()]),
                'createdAt' => $createdAt,
                'updatedAt' => $createdAt,
            ]),
        ];
    }

    /**
     * @return AppliedCouponData[]
     */
    private function buildCoupons($order, $currency, $createdAt)
    {
        $coupons = [];
        foreach ($order->get_items('coupon') as $coupon) {
            /** @var \WC_Order_Item_Coupon $coupon */
            $code = $coupon->get_code();
            if (!$code) {
                continue;
            }
            $coupons[] = AppliedCouponData::make([
                'code'      => $code,
                'amount'    => MigratorHelper::toCents($coupon->get_discount(), $currency),
                'couponId'  => MigratorHelper::couponIdByCode($code),
                'createdAt' => $createdAt,
                'updatedAt' => $createdAt,
            ]);
        }
        return $coupons;
    }

    /**
     * @return TaxRateData[]
     */
    private function buildTaxRates($order, $currency, $createdAt)
    {
        $rates     = [];
        $rateMap   = TaxRateMigrator::rateMap();
        $inclusive = function_exists('wc_prices_include_tax') && wc_prices_include_tax();
        $country   = $order->get_billing_country();
        $db        = fluentCart('db');

        foreach ($order->get_items('tax') as $tax) {
            /** @var \WC_Order_Item_Tax $tax */
            $orderTax    = MigratorHelper::toCents($tax->get_tax_total(), $currency);
            $shippingTax = MigratorHelper::toCents($tax->get_shipping_tax_total(), $currency);
            $taxAmount   = $orderTax + $shippingTax;
            if (!$taxAmount) {
                continue;
            }

            // FluentCart permits only one row for each (order_id, tax_rate_id).
            // Multiple Woo rates can map to the same FluentCart country/state
            // rate, so accumulate their totals into that one row and retain each
            // source component in meta.rates.
            $sourceRateId = (int) $tax->get_rate_id();
            $fctRateId    = (int) ($rateMap[$sourceRateId] ?? 0);
            $fctRate      = $fctRateId ? $db->table('fct_tax_rates')->where('id', $fctRateId)->first() : null;
            $ratePct      = method_exists($tax, 'get_rate_percent')
                ? (float) $tax->get_rate_percent()
                : ($fctRate ? (float) $fctRate->rate : 0.0);

            if (!isset($rates[$fctRateId])) {
                $rates[$fctRateId] = TaxRateData::make([
                    'taxRateId' => $fctRateId,
                    'meta'      => [
                        'inclusive'     => $inclusive,
                        'rates'         => [],
                        'tax_country'   => $country,
                        'migrated_from' => 'woocommerce',
                    ],
                    'createdAt' => $createdAt,
                    'updatedAt' => $createdAt,
                ]);
            }

            $rate = $rates[$fctRateId];
            $rate->shippingTax += $shippingTax;
            $rate->orderTax    += $orderTax;
            $rate->totalTax    += $taxAmount;
            $rate->meta['rates'][] = [
                'rate_id'        => $fctRateId,
                'source_rate_id' => $sourceRateId,
                'label'          => $tax->get_label(),
                'tax_amount'     => $taxAmount,
                'rate'           => $ratePct,
                'rate_percent'   => $ratePct,
                'for_shipping'   => $fctRate ? ($fctRate->for_shipping ?? '') : ($shippingTax > 0 ? 'yes' : ''),
                'country'        => $fctRate ? ($fctRate->country ?: $country) : $country,
                'is_compound'    => method_exists($tax, 'is_compound')
                    ? (bool) $tax->is_compound()
                    : (bool) ($fctRate->is_compound ?? false),
                'taxable_amount' => $ratePct > 0 ? (int) round($taxAmount * 100 / $ratePct) : 0,
            ];
        }

        return array_values($rates);
    }

    /**
     * Map WooCommerce order notes (system + customer) to fct_activity rows.
     *
     * @return ActivityData[]
     */
    private function buildActivities($order, $orderId)
    {
        if (!function_exists('wc_get_order_notes')) {
            return [];
        }

        $activities = [];
        foreach (wc_get_order_notes(['order_id' => $orderId]) as $note) {
            $content = trim((string) $note->content);
            if ($content === '') {
                continue;
            }

            $date = ($note->date_created instanceof \WC_DateTime)
                ? $note->date_created->date('Y-m-d H:i:s')
                : (string) $note->date_created;

            $activities[] = ActivityData::make([
                'moduleType' => 'FluentCart\App\Models\Order',
                'moduleId'   => $orderId,
                'moduleName' => 'Order',
                'title'      => $note->customer_note ? 'Note to customer' : 'Order note',
                'content'    => $content,
                'createdBy'  => $note->added_by ?: 'Migrator',
                'createdAt'  => $date,
                'updatedAt'  => $date,
            ]);
        }

        return $activities;
    }

    /**
     * @return SubscriptionData[]
     */
    private function buildSubscriptions($order, $orderId, $currency, $createdAt)
    {
        if (!function_exists('wcs_get_subscriptions_for_order')) {
            return [];
        }

        $subscriptions = wcs_get_subscriptions_for_order($orderId, ['order_type' => ['parent']]);
        $out           = [];

        foreach ($subscriptions as $wcSub) {
            $out[] = $this->buildSubscription($wcSub, $order, $currency, $createdAt);
        }

        return $out;
    }

    /**
     * @param \WC_Subscription $wcSub
     * @param \WC_Order        $order the order the subscription is written under
     */
    private function buildSubscription($wcSub, $order, $currency, $createdAt)
    {
        $productId = 0;
        $variation = 0;
        $itemName  = '';
        foreach ($wcSub->get_items() as $subItem) {
            $productId = (int) $subItem->get_product_id();
            $variation = (int) $subItem->get_variation_id();
            $itemName  = $subItem->get_name();
            break;
        }

        $map       = $this->mapProduct($productId, $variation);
        $signupFee = method_exists($wcSub, 'get_sign_up_fee')
            ? MigratorHelper::toCents($wcSub->get_sign_up_fee(), $currency)
            : 0;

        // WC get_total() is tax-inclusive; split it so recurring_amount is
        // ex-tax, recurring_tax_total is the tax, recurring_total the gross
        // (recurring_amount + recurring_tax_total) — matches EDD semantics.
        $recurringTotal = MigratorHelper::toCents($wcSub->get_total(), $currency);
        $recurringTax   = method_exists($wcSub, 'get_total_tax')
            ? MigratorHelper::toCents($wcSub->get_total_tax(), $currency)
            : 0;
        $recurringAmount = max(0, $recurringTotal - $recurringTax);

        $status     = MigratorHelper::subscriptionStatus($wcSub->get_status(), $wcSub->get_date('end'), $wcSub->get_date('trial_end'));
        list($billTimes, $cycleMeta) = $this->subscriptionBillTimes($wcSub, $status, $currency);
        $subProduct = wc_get_product($variation ?: $productId);
        $trialDays  = ($subProduct && class_exists('WC_Subscriptions_Product'))
            ? (int) \WC_Subscriptions_Product::get_trial_length($subProduct)
            : 0;

        // Renewals are handled by FluentCart's store-managed invoice engine
        // (WooCommerce Subscriptions has no gateway subscription object to
        // hand off). The collection method decides how each renewal is paid:
        //   - system : a reusable gateway token is on file and FluentCart's
        //              gateway can auto-charge it (Stripe pm_ + customer).
        //   - manual : no auto-chargeable token — FluentCart issues the
        //              renewal invoice and the customer pays it.
        $collection = $this->resolveSubscriptionCollection($wcSub, $order);

        // WCS clears next_payment on pending-cancel; FluentCart ends canceled access from next_billing_date.
        $nextBillingDate = $this->nullableDate($wcSub->get_date($wcSub->get_status() === 'pending-cancel' ? 'end' : 'next_payment'));

        // Without this marker FluentCart guesses leftover access from the last paid order.
        // It is read only when next_billing_date is empty, and a REST cancel can leave next_payment set.
        $expiryMeta = [];
        if (in_array($wcSub->get_status(), ['cancelled', 'switched'], true)) {
            $nextBillingDate = null;
            $expiryMeta['validity_expired_at'] = $this->nullableDate($wcSub->get_date('end'))
                ?: ($this->nullableDate($wcSub->get_date('cancelled')) ?: gmdate('Y-m-d H:i:s'));
        }

        return SubscriptionData::make([
            'productId'            => $map['post_id'],
            'itemName'             => $itemName,
            'variationId'          => $map['variation_id'] ?: 0,
            'billingInterval'      => MigratorHelper::repeatInterval($wcSub->get_billing_period(), $wcSub->get_billing_interval()),
            'signupFee'            => max(0, $signupFee),
            'initialTaxTotal'      => MigratorHelper::toCents($order->get_total_tax(), $currency),
            'recurringAmount'      => $recurringAmount,
            'recurringTaxTotal'    => $recurringTax,
            'recurringTotal'       => $recurringTotal,
            'billTimes'            => $billTimes,
            'trialDays'            => $trialDays,
            'collectionMethod'     => $collection['method'],
            'expireAt'             => $this->nullableDate($wcSub->get_date('end')),
            'trialEndsAt'          => $this->nullableDate($wcSub->get_date('trial_end')),
            'canceledAt'           => in_array($wcSub->get_status(), ['cancelled', 'pending-cancel'], true)
                ? ($this->nullableDate($wcSub->get_date('cancelled')) ?: gmdate('Y-m-d H:i:s'))
                : null,
            'nextBillingDate'      => $nextBillingDate,
            'vendorCustomerId'     => $collection['customerId'] ?: null,
            'status'               => $status,
            'currentPaymentMethod' => MigratorHelper::gatewaySlug($wcSub->get_payment_method() ?: $order->get_payment_method()),
            'createdAt'            => $createdAt,
            'updatedAt'            => current_time('mysql'),
            'activities'           => $this->buildSubscriptionNotes($wcSub->get_id(), $createdAt),
            'meta'                 => array_merge($collection['meta'], $cycleMeta, $expiryMeta),
            'config'               => [
                'wc_subscription_id' => $wcSub->get_id(),
                'billing_interval'   => (int) $wcSub->get_billing_interval(),
                'billing_schedule'   => $this->subscriptionSchedule($wcSub, $subProduct),
                'currency'           => $currency,
                'switched'           => (function_exists('wcs_order_contains_switch') && wcs_order_contains_switch($order)) ? 'yes' : 'no',
                'migration_source'   => 'woocommerce',
            ],
        ]);
    }

    /**
     * bill_times from the subscription's own end date, never the product's
     * current length (edited after purchase, counted in periods not payments).
     * The paid count uses the same payment statuses the recount counts, so the
     * recount completes the subscription only when WCS has no payment left.
     * FluentCart's live count (Subscription::calculateBillCount) counts
     * succeeded charges over 0 instead; the returned meta adds back paid $0
     * orders and takes away fully refunded ones so both counts agree.
     * 0 = no limit, also for statuses that no longer bill.
     *
     * @param \WC_Subscription $wcSub
     * @return array{0:int,1:array<string,int>}
     */
    private function subscriptionBillTimes($wcSub, $status, $currency)
    {
        $endTime = (int) $wcSub->get_time('end');
        $billing = [Status::SUBSCRIPTION_ACTIVE, Status::SUBSCRIPTION_TRIALING, Status::SUBSCRIPTION_PAUSED, Status::SUBSCRIPTION_PENDING];
        if (!$endTime || !in_array($status, $billing, true) || !function_exists('wcs_add_time')) {
            return [0, []];
        }

        $migratable = $this->migratableStatuses();
        $paid = $paidFree = $refunded = 0;
        foreach (['parent', 'renewal'] as $orderType) {
            foreach ($wcSub->get_related_orders('all', $orderType) as $relatedOrder) {
                // Count only orders the import writes: migratePage() skips
                // unregistered statuses, migrateOrder() empty orders.
                if (!in_array('wc-' . $relatedOrder->get_status(), $migratable, true) || !$relatedOrder->get_items()) {
                    continue;
                }
                $paymentStatus = MigratorHelper::paymentStatus($relatedOrder);
                $total         = MigratorHelper::toCents($relatedOrder->get_total(), $currency);
                if (in_array($paymentStatus, [Status::PAYMENT_PAID, Status::PAYMENT_PARTIALLY_REFUNDED], true)) {
                    $paid++;
                    if ($total <= 0) {
                        $paidFree++;
                    }
                } elseif ($paymentStatus === Status::PAYMENT_REFUNDED && $total > 0) {
                    $refunded++;
                }
            }
        }

        $storedNext = (int) $wcSub->get_time('next_payment');
        $overdue    = $storedNext && $storedNext < time();

        // One payment is still owed: the unpaid parent of a pending sub, an
        // unpaid renewal while no later payment is scheduled, or an active sub
        // whose due renewal was never created (stalled cron). An on-hold sub
        // with nothing unpaid owes nothing: WCS restarts from the last payment.
        $lastOrder = $wcSub->get_last_order('all', ['parent', 'renewal']);
        $lastDue   = $lastOrder && $lastOrder->get_items() && $lastOrder->get_total() > 0
            && $lastOrder->has_status(['pending', 'failed', 'on-hold']);
        $owed      = 0;
        if ($lastDue && ((int) $lastOrder->get_id() === (int) $wcSub->get_parent_id() || !$storedNext || $overdue)) {
            $owed = 1;
        } elseif ($overdue && in_array($status, [Status::SUBSCRIPTION_ACTIVE, Status::SUBSCRIPTION_TRIALING], true)) {
            $owed = 1;
        }

        // A missing or past next payment date is recalculated the way WCS does
        // on reactivation: from the last order, at least 2 hours ahead.
        $next = $storedNext;
        if ($next < time()) {
            $calculated = $wcSub->calculate_date('next_payment');
            $next       = $calculated ? (int) wcs_date_to_time($calculated) : 0;
        }

        // WCS takes no payment within 23 hours of the end date.
        $remaining = 0;
        while ($next && $next + 23 * HOUR_IN_SECONDS <= $endTime) {
            $remaining++;
            $following = (int) wcs_add_time($wcSub->get_billing_interval(), $wcSub->get_billing_period(), $next);
            if ($following <= $next) {
                break;
            }
            $next = $following;
        }

        // recountSubscriptions() resets bill_times to core's count of the cycles
        // actually imported plus this, so an order that fails to import is not counted.
        return [
            max(1, $paid + $owed + $remaining),
            array_filter(['billed_cycles_offset' => $paidFree, 'billed_cycles_deduction' => $refunded])
                + ['migration_cycles_due' => $owed + $remaining],
        ];
    }

    /**
     * Snapshot the WooCommerce billing schedule as config.billing_schedule —
     * FluentCart's renewal engine (SubscriptionHelper::getBillingSchedule)
     * reads it over the billing_interval slug, so period×interval combos with
     * no native slug (every 2 weeks) and calendar-synced billing days survive
     * migration without any migrator hook at renewal time.
     *
     * The anchor is derived from the subscription's own next payment date —
     * that is the schedule WCS actually runs, synced or not. Product-level
     * sync meta (day of week / day of month / {day, month} for annual) wins
     * when present: WCS stores month-day 28 to mean "last day of the month",
     * kept here as anchor day 31 so short-month clamping reproduces it.
     */
    private function subscriptionSchedule($wcSub, $subProduct)
    {
        $period   = (string) $wcSub->get_billing_period();
        $interval = max(1, (int) $wcSub->get_billing_interval());
        $anchor   = [];

        $anchorDate = $this->nullableDate($wcSub->get_date('next_payment'))
            ?: $this->nullableDate($wcSub->get_date('trial_end'));

        if ($anchorDate && ($ts = strtotime($anchorDate . ' UTC'))) {
            if ($period === 'week') {
                $anchor['weekday'] = (int) gmdate('N', $ts);
            } elseif ($period === 'month') {
                $anchor['day'] = (int) gmdate('j', $ts);
            } elseif ($period === 'year') {
                $anchor['day']   = (int) gmdate('j', $ts);
                $anchor['month'] = (int) gmdate('n', $ts);
            }
        }

        $sync = ($subProduct && class_exists('WC_Subscriptions_Synchroniser'))
            ? \WC_Subscriptions_Synchroniser::get_products_payment_day($subProduct)
            : 0;

        if ($sync) {
            if ($period === 'week' && (int) $sync >= 1 && (int) $sync <= 7) {
                $anchor['weekday'] = (int) $sync;
            } elseif ($period === 'month' && (int) $sync > 0) {
                $anchor['day'] = ((int) $sync >= 28) ? 31 : (int) $sync;
            } elseif ($period === 'year' && is_array($sync)) {
                if (!empty($sync['day'])) {
                    $anchor['day'] = ((int) $sync['day'] >= 28) ? 31 : (int) $sync['day'];
                }
                if (!empty($sync['month'])) {
                    $anchor['month'] = (int) $sync['month'];
                }
            }
        }

        return [
            'period'   => $period,
            'interval' => $interval,
            'anchor'   => $anchor,
        ];
    }

    /**
     * Decide how a migrated WooCommerce subscription's renewals get paid, and
     * carry the reusable token when FluentCart can auto-charge it.
     *
     * `system` is returned ONLY when the saved token is genuinely chargeable by
     * FluentCart's system-charge engine, so a migrated subscription never lands
     * in a state that fails every renewal:
     *   - the subscription is not flagged for manual renewal;
     *   - the gateway is Stripe with a PaymentMethod token (`pm_…`) plus its
     *     Stripe customer id — the exact pair Stripe::chargeRenewalInvoice()
     *     needs (vendor_customer_id + active_payment_method token). For
     *     WooPayments the `pm_` must be in the Stripe card-copy map
     *     (StripeCardMap), be a card, and the order the sub is written under must
     *     migrate as live (FluentCart takes the sub's mode from that order);
     *   - or PayPal Payments (ppcp) with a PayPal Vault v3 token on the WP user
     *     plus the vault customer id — what Processor::chargeVaultedRenewal()
     *     sends as `vault_id`;
     *   - the FluentCart gateway actually declares `system_subscription`.
     *
     * Everything else stays `manual` (store-issued invoice the customer pays):
     *   - legacy Stripe source/card tokens (`src_…`/`card_…`) aren't usable as a
     *     PaymentMethod;
     *   - WooPayments Link cards, test-mode cards and cards missing from the map;
     *   - PayPal subs billed by PayPal itself (`ppcp_subscription`), or with no
     *     PayPal-type vault token on the user;
     *   - offline / unknown gateways have nothing to charge.
     *
     * @return array{method:string,customerId:string,meta:array<string,mixed>}
     */
    private function resolveSubscriptionCollection($wcSub, $order)
    {
        $slug = MigratorHelper::gatewaySlug($wcSub->get_payment_method());

        $result = [
            'method'     => 'manual',
            'customerId' => $this->subscriptionCustomerId($wcSub),
            'meta'       => [],
        ];

        // Use the stored manual-renewal flag, NOT WC_Subscription::is_manual():
        // is_manual() also returns true under the WooCommerce Subscriptions
        // "duplicate site" lock (any staging clone) and when the live gateway
        // isn't currently available — staging/runtime artifacts that would
        // wrongly downgrade every token-backed subscription to manual. The flag
        // reflects the merchant/customer's actual choice.
        $requiresManual = method_exists($wcSub, 'get_requires_manual_renewal')
            ? $wcSub->get_requires_manual_renewal()
            : $wcSub->get_meta('_requires_manual_renewal');
        if (filter_var($requiresManual, FILTER_VALIDATE_BOOLEAN)) {
            return $result;
        }

        if ($slug === 'stripe' && $this->gatewayCanSystemCharge('stripe')) {
            $customer = (string) $wcSub->get_meta('_stripe_customer_id');

            if (strpos((string) $wcSub->get_payment_method(), 'woocommerce_payments') === 0) {
                $oldToken = $this->wooPaymentsChargedCard($wcSub);
                $token    = $this->wooPaymentsCopiedCard($wcSub, $oldToken, $order);
            } else {
                $oldToken = $token = (string) $wcSub->get_meta('_stripe_source_id');
            }

            // Payment Plugins for Stripe keeps the same pair under its own keys, on
            // every gateway it ships; used only when the official pair is not
            // chargeable. Taken as one pair so a customer from one set never meets
            // a payment method from the other.
            $ppCustomer = (string) $wcSub->get_meta('_wc_stripe_customer');
            $ppToken    = (string) $wcSub->get_meta('_payment_method_token');
            if (strpos((string) $wcSub->get_payment_method(), 'woocommerce_payments') !== 0
                && ($customer === '' || strpos($token, 'pm_') !== 0)
                && strpos($ppCustomer, 'cus_') === 0
                && strpos($ppToken, 'pm_') === 0
            ) {
                $customer = $ppCustomer;
                $oldToken = $token = $ppToken;
            }

            // Only a PaymentMethod (pm_) is chargeable off-session via
            // payment_intents; src_/card_ legacy tokens are not.
            if ($customer !== '' && strpos($token, 'pm_') === 0) {
                $type    = $this->stripeMethodType($oldToken);
                $details = $type === 'card'
                    ? array_merge(['type' => 'card', 'payment_method_id' => $token], $this->stripeCardDetails($oldToken))
                    : ['type' => $type, 'payment_method_id' => $token];

                $result['method']     = 'system';
                $result['customerId'] = $customer;
                $result['meta']['active_payment_method'] = [
                    'method'           => 'stripe',
                    'type'             => $type,
                    'vendor_method_id' => $token,
                    'details'          => $details,
                ];
            }
        }

        if ($wcSub->get_payment_method() === 'ppcp-gateway' && $this->gatewayCanSystemCharge('paypal')) {
            $paypal = $this->ppcpVaultMethod($wcSub);
            if ($paypal) {
                $result['method']     = 'system';
                $result['customerId'] = $paypal['customerId'];
                $result['meta']['active_payment_method'] = $paypal['method'];
            }
        }

        return $result;
    }

    /**
     * Card WooPayments renews with: the sub's last payment token. A failed renewal
     * paid with a new card adds a token but leaves `_payment_method_id` stale.
     *
     * @return string
     */
    private function wooPaymentsChargedCard($wcSub)
    {
        $tokenIds = $wcSub->get_payment_tokens();
        $tokenId  = $tokenIds ? end($tokenIds) : 0;
        $wcToken  = $tokenId && class_exists('WC_Payment_Tokens') ? \WC_Payment_Tokens::get($tokenId) : null;

        if ($wcToken) {
            return (string) $wcToken->get_token();
        }

        return (string) $wcSub->get_meta('_payment_method_id');
    }

    /**
     * New PaymentMethod id of a WooPayments card copied into the merchant's own
     * Stripe account, or '' when it must stay manual: not in the map, Link (Stripe
     * does not copy it), or the order the sub is written under is test mode (the
     * copy is of the live account; FluentCart renews the sub in that order's mode).
     *
     * @param \WC_Order $order the order the subscription is written under
     * @return string
     */
    private function wooPaymentsCopiedCard($wcSub, $oldToken, $order)
    {
        $newToken = $oldToken !== '' ? StripeCardMap::newId($oldToken) : '';
        if ($newToken === '') {
            return '';
        }

        $details = json_decode((string) $wcSub->get_meta('_wcpay_payment_method_details'), true);
        $type    = is_array($details) ? (string) ($details['type'] ?? '') : '';
        if ($type !== 'card' && !($type === '' && $this->stripeCardDetails($oldToken))) {
            return '';
        }

        if (MigratorHelper::orderMode($order) !== Status::ORDER_MODE_LIVE) {
            return '';
        }

        return $newToken;
    }

    /**
     * PayPal Payments renews from the WP user's vault: the first `ppcp-gateway`
     * token, charged as `vault_id`. Only a PayPal-type token qualifies, since
     * FluentCart sends `payment_source.paypal`. Returns null to keep it manual.
     *
     * @return array{customerId:string,method:array<string,mixed>}|null
     */
    private function ppcpVaultMethod($wcSub)
    {
        if (!class_exists('WC_Payment_Tokens') || !class_exists('\FluentCart\App\Services\Payments\PaymentHelper')) {
            return null;
        }

        // PayPal bills this sub on its own schedule; a system charge would bill twice.
        if ($wcSub->get_meta('ppcp_subscription')) {
            return null;
        }

        $userId     = (int) $wcSub->get_user_id();
        $customerId = $this->ppcpCustomerId($userId);
        if (!$userId || $customerId === '') {
            return null;
        }

        $token = null;
        foreach (\WC_Payment_Tokens::get_customer_tokens($userId, 'ppcp-gateway') as $candidate) {
            if ($candidate->get_type() === 'PayPal' && $candidate->get_token() !== '') {
                $token = $candidate;
                break;
            }
        }
        if (!$token) {
            return null;
        }

        $email = method_exists($token, 'get_email') ? (string) $token->get_email() : '';
        if ($email === '' && ($parent = $wcSub->get_parent())) {
            $email = (string) $parent->get_meta('_ppcp_paypal_payer_email');
        }

        $method = \FluentCart\App\Services\Payments\PaymentHelper::parsePaymentMethodDetails('paypal', [
            'email'    => $email,
            'payer_id' => '',
            'name'     => trim($wcSub->get_billing_first_name() . ' ' . $wcSub->get_billing_last_name()),
        ]);
        $method['vendor_method_id'] = (string) $token->get_token();

        return ['customerId' => $customerId, 'method' => $method];
    }

    /**
     * PayPal vault customer id, kept per WP user by PayPal Payments.
     *
     * @return string
     */
    private function ppcpCustomerId($userId)
    {
        if (!$userId) {
            return '';
        }

        return (string) (get_user_meta($userId, '_ppcp_target_customer_id', true) ?: get_user_meta($userId, 'ppcp_customer_id', true));
    }

    /**
     * Whether the installed FluentCart gateway advertises token-based renewal
     * charging (`system_subscription`). Cached per slug. Degrades to false when
     * the gateway addon isn't registered.
     */
    private function gatewayCanSystemCharge($slug)
    {
        static $cache = [];

        if (!isset($cache[$slug])) {
            $can = false;
            if (class_exists('\FluentCart\App\Modules\PaymentMethods\Core\GatewayManager')) {
                $gateway = \FluentCart\App\Modules\PaymentMethods\Core\GatewayManager::getInstance($slug);
                $can = $gateway && method_exists($gateway, 'has') && $gateway->has('system_subscription');
            }
            $cache[$slug] = $can;
        }

        return $cache[$slug];
    }

    /**
     * Stripe PaymentMethod type from the token's WooCommerce vault row type:
     * Payment Plugins writes Stripe_Sepa / Stripe_ACH / Stripe_Bacs / Stripe_Becs,
     * the official plugin the Stripe type (sepa for SEPA). Anything else, or no
     * vault row, is taken as a card.
     *
     * @return string
     */
    private function stripeMethodType($token)
    {
        global $wpdb;
        $vaultType = strtolower((string) $wpdb->get_var($wpdb->prepare(
            "SELECT type FROM {$wpdb->prefix}woocommerce_payment_tokens WHERE token = %s ORDER BY token_id DESC LIMIT 1",
            $token
        )));

        $map = [
            'stripe_sepa'     => 'sepa_debit',
            'sepa'            => 'sepa_debit',
            'stripe_ach'      => 'us_bank_account',
            'us_bank_account' => 'us_bank_account',
            'stripe_bacs'     => 'bacs_debit',
            'bacs_debit'      => 'bacs_debit',
            'stripe_becs'     => 'au_becs_debit',
            'au_becs_debit'   => 'au_becs_debit',
            'acss_debit'      => 'acss_debit',
        ];

        return isset($map[$vaultType]) ? $map[$vaultType] : 'card';
    }

    /**
     * Card display info (brand / last4 / expiry) for a Stripe PaymentMethod, read
     * from the WooCommerce payment-tokens vault (WC_Payment_Token_CC). FluentCart's
     * admin + customer portal render the card-on-file from
     * active_payment_method.details.brand/last_4 (Subscription::getPaymentMethodText),
     * so without these the saved card shows blank even though the token charges fine.
     *
     * Looks the token up by its string in the vault (not scoped to the
     * subscription's customer — WooCommerce can hold the same card under a
     * different user row), then hydrates the WC_Payment_Token for its getters.
     * Returns an empty array when the store kept only the raw source id (no vault
     * row) — the token still migrates, the display is just sparser.
     *
     * @return array{brand?:string,last_4?:string,exp_month?:string,exp_year?:string}
     */
    private function stripeCardDetails($token)
    {
        if (!$token || !class_exists('WC_Payment_Tokens')) {
            return [];
        }

        global $wpdb;
        $tokenId = $wpdb->get_var($wpdb->prepare(
            "SELECT token_id FROM {$wpdb->prefix}woocommerce_payment_tokens WHERE token = %s ORDER BY token_id DESC LIMIT 1",
            $token
        ));
        if (!$tokenId) {
            return [];
        }

        $wcToken = \WC_Payment_Tokens::get((int) $tokenId);
        if (!($wcToken instanceof \WC_Payment_Token_CC)) {
            return [];
        }

        return array_filter([
            'brand'     => $wcToken->get_card_type(),
            'last_4'    => $wcToken->get_last4(),
            'exp_month' => $wcToken->get_expiry_month(),
            'exp_year'  => $wcToken->get_expiry_year(),
        ], function ($v) {
            return $v !== '' && $v !== null;
        });
    }

    /**
     * Gateway customer id of the WC subscription (Stripe customer, or the PayPal
     * Payments vault customer on the WP user), kept on the FluentCart
     * subscription as an accurate reference.
     *
     * @return string
     */
    private function subscriptionCustomerId($wcSub)
    {
        $method = (string) $wcSub->get_payment_method();

        if (strpos($method, 'woocommerce_payments') === 0) {
            return (string) $wcSub->get_meta('_stripe_customer_id');
        }
        if (strpos($method, 'stripe') !== false) {
            return (string) ($wcSub->get_meta('_stripe_customer_id') ?: $wcSub->get_meta('_wc_stripe_customer'));
        }
        if (strpos($method, 'ppcp') === 0) {
            return $this->ppcpCustomerId((int) $wcSub->get_user_id());
        }
        if (strpos($method, 'paypal') !== false) {
            return (string) $wcSub->get_meta('_paypal_payer_id');
        }

        return '';
    }

    /**
     * WooCommerce subscription notes (a subscription is order-like) → ActivityData.
     * Module type/id are set by the writer when the subscription is inserted.
     *
     * @return ActivityData[]
     */
    private function buildSubscriptionNotes($wcSubscriptionId, $fallbackDate)
    {
        if (!function_exists('wc_get_order_notes')) {
            return [];
        }

        $out = [];
        foreach (wc_get_order_notes(['order_id' => $wcSubscriptionId]) as $note) {
            $content = trim((string) $note->content);
            if ($content === '') {
                continue;
            }
            $date = ($note->date_created instanceof \WC_DateTime)
                ? $note->date_created->date('Y-m-d H:i:s')
                : (string) $note->date_created;

            $out[] = ActivityData::make([
                'title'     => $note->customer_note ? 'Note to customer' : 'Subscription note',
                'content'   => $content,
                'createdBy' => $note->added_by ?: 'Migrator',
                'createdAt' => $date ?: $fallbackDate,
                'updatedAt' => $date ?: $fallbackDate,
            ]);
        }

        return $out;
    }

    /**
     * Build a placeholder (canceled) subscription for a renewal order whose
     * parent subscription wasn't migrated, so the renewal transaction still
     * links to a subscription. Mirrors the EDD source's dummy subscription.
     */
    private function buildDummySubscription($order, $currency, $createdAt, $wcSubscriptionId = 0)
    {
        $item = null;
        foreach ($order->get_items() as $lineItem) {
            $item = $lineItem;
            break;
        }
        if (!$item) {
            return null;
        }

        $map       = $this->mapProduct((int) $item->get_product_id(), (int) $item->get_variation_id());
        $recurring = MigratorHelper::toCents($order->get_total(), $currency);

        return SubscriptionData::make([
            'productId'            => $map['post_id'],
            'itemName'             => $item->get_name(),
            'variationId'          => $map['variation_id'] ?: 0,
            'billingInterval'      => 'monthly',
            'recurringAmount'      => $recurring,
            'recurringTotal'       => $recurring,
            'status'               => Status::SUBSCRIPTION_CANCELED,
            'collectionMethod'     => 'manual',
            'currentPaymentMethod' => MigratorHelper::gatewaySlug($order->get_payment_method()),
            'createdAt'            => $createdAt,
            'updatedAt'            => current_time('mysql'),
            'config'               => [
                'dummy'              => true,
                'currency'           => $currency,
                'reason'             => 'renewal_without_parent_subscription',
                'wc_subscription_id' => $wcSubscriptionId ?: null,
            ],
        ]);
    }

    /**
     * Resolve the migrated FluentCart subscription a WC renewal order belongs to,
     * preferring the real migrated subscription and falling back to a placeholder
     * already created for a deleted/trashed source subscription.
     *
     * @param int[] $sourceSubIds source WC subscription ids this renewal renews
     *                            (incl. ids whose subscription post is now gone)
     * @return array{id:int,parent_order_id:int}|null id = fct_subscriptions.id,
     *         parent_order_id = the subscription's first order id (reused 1:1 as
     *         the FluentCart order id), used to stamp the renewal's parent_id.
     */
    private function findRenewalSubscription($orderId, array $sourceSubIds = [])
    {
        $db = fluentCart('db');

        // 1. Real subscription: the renewal's parent order was migrated and
        //    created a subscription (matched by parent_order_id, reused 1:1).
        if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
            foreach (wcs_get_subscriptions_for_renewal_order($orderId) as $wcSub) {
                $parentId = (int) $wcSub->get_parent_id();
                if (!$parentId) {
                    continue;
                }
                $fctSub = $db->table('fct_subscriptions')->where('parent_order_id', $parentId)->first();
                if ($fctSub) {
                    return ['id' => (int) $fctSub->id, 'parent_order_id' => $parentId];
                }
            }
        }

        // 2. A placeholder, or a subscription carried by an earlier renewal
        //    (wc_no_parent), already stands in for this source subscription —
        //    link to it instead of spawning another, so each one yields exactly
        //    one row, not one per renewal order. Keyed on config.wc_subscription_id,
        //    never vendor_subscription_id: a Woo id there is sent to the gateway.
        foreach ($sourceSubIds as $wcSubId) {
            $candidates = $db->table('fct_subscriptions')
                ->select(['id', 'parent_order_id', 'config'])
                // A JSON column reads back as `"key": value`, so match the keys only.
                ->where(function ($query) {
                    $query->where('config', 'like', '%"dummy"%')
                        ->orWhere('config', 'like', '%"wc_no_parent"%');
                })
                ->where('config', 'like', '%"wc_subscription_id"%')
                ->get();
            foreach ($candidates as $fctSub) {
                // On a re-run the order that carries the row is about to be
                // deleted with it; linking to it would make the order its own parent.
                if ((int) $fctSub->parent_order_id === (int) $orderId) {
                    continue;
                }
                $config = json_decode((string) $fctSub->config, true);
                if (is_array($config)
                    && (!empty($config['dummy']) || !empty($config['wc_no_parent']))
                    && (int) Arr::get($config, 'wc_subscription_id') === (int) $wcSubId) {
                    return ['id' => (int) $fctSub->id, 'parent_order_id' => (int) $fctSub->parent_order_id];
                }
            }
        }

        return null;
    }

    /**
     * The first source subscription that still exists but has no parent order
     * that will be migrated (created by an admin, or its parent order was
     * deleted, trashed or is in a skipped status). Such a subscription is never
     * built by buildSubscriptions(), which runs on migrated parent orders only.
     *
     * @param int[] $sourceSubIds
     * @return \WC_Subscription|null
     */
    private function parentlessSourceSubscription(array $sourceSubIds)
    {
        if (!function_exists('wcs_get_subscription')) {
            return null;
        }

        foreach ($sourceSubIds as $wcSubId) {
            $wcSub = wcs_get_subscription($wcSubId);
            if (!$wcSub || $wcSub->get_status() === 'trash') {
                continue;
            }
            $parent = $wcSub->get_parent_id() ? wc_get_order($wcSub->get_parent_id()) : null;
            if (!$parent || !in_array('wc-' . $parent->get_status(), $this->migratableStatuses(), true)) {
                return $wcSub;
            }
        }

        return null;
    }

    /**
     * Source WooCommerce subscription ids a renewal order renews — read straight
     * from order meta so the link survives even when the subscription post was
     * deleted (WC's wcs_get_subscriptions_for_renewal_order can't rehydrate a
     * missing subscription). HPOS-safe via the order's own meta accessor.
     *
     * @return int[]
     */
    private function renewalSubscriptionIds($order)
    {
        $ids = [];
        foreach ((array) $order->get_meta('_subscription_renewal', false) as $meta) {
            $value = (is_object($meta) && isset($meta->value)) ? $meta->value : $meta;
            $id    = (int) $value;
            if ($id) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /* -----------------------------------------------------------------
     | Product mapping & misc
     * ----------------------------------------------------------------- */

    /**
     * @return array{post_id:int,variation_id:?int,post_title:string,title:string}
     */
    private function mapProduct($wcProductId, $wcVariationId)
    {
        $result = ['post_id' => 0, 'variation_id' => null, 'post_title' => '', 'title' => ''];

        if (!$wcProductId) {
            return $result;
        }

        $fctPostId = (int) get_post_meta($wcProductId, MigratorHelper::WC_TO_FCT_META, true);
        if ($fctPostId && get_post($fctPostId)) {
            $result['post_id']    = $fctPostId;
            $result['post_title'] = get_the_title($fctPostId);

            $lookupKey = $wcVariationId ?: '0';
            $varMap    = get_post_meta($fctPostId, MigratorHelper::VARIATION_MAP_META, true);
            if (is_array($varMap) && isset($varMap[$lookupKey])) {
                $result['variation_id'] = (int) $varMap[$lookupKey];
            }
        }

        if ($wcVariationId) {
            $variation = wc_get_product($wcVariationId);
            if ($variation && method_exists($variation, 'get_attribute_summary')) {
                $result['title'] = (string) $variation->get_attribute_summary();
            }
        }

        return $result;
    }

    private function feeTotal($order, $currency)
    {
        $total = 0;
        foreach ($order->get_items('fee') as $fee) {
            $total += MigratorHelper::toCents($fee->get_total(), $currency);
        }
        return $total;
    }

    /**
     * FluentCart shipping status for a migrated order. Core convention (see
     * SubscriptionService/RenewalService): only physically-fulfilled orders
     * carry a shipping status, everything else stays ''. A WC 'completed'
     * order has been fulfilled, so it lands as shipped rather than flooding
     * the unshipped fulfillment queue with historical orders.
     */
    private function shippingStatus($order, $fulfillmentType)
    {
        if ($fulfillmentType !== 'physical') {
            return '';
        }

        return $order->get_status() === 'completed'
            ? Status::SHIPPING_SHIPPED
            : Status::SHIPPING_UNSHIPPED;
    }

    /**
     * @param OrderItemData[] $items
     */
    private function orderFulfillmentType($items)
    {
        $types = array_values(array_unique(array_map(function ($i) { return $i->fulfillmentType; }, $items)));
        return count($types) === 1 ? $types[0] : 'physical';
    }

    /**
     * A bare Woo order number gets the store's invoice prefix so migrated
     * orders read like native ones ("INV-123"). When a sequential-numbers
     * plugin already formatted the number (differs from the raw id), keep it
     * verbatim — that is the number customers hold on their receipts.
     */
    private function invoiceNo($order, $wcOrderId)
    {
        $number = (string) $order->get_order_number();

        if ($number !== (string) $wcOrderId) {
            return $number;
        }

        return \FluentCart\App\Services\OrderService::getInvoicePrefix() . $number;
    }

    private function resolveOrderType($order)
    {
        if (function_exists('wcs_order_contains_renewal') && wcs_order_contains_renewal($order)) {
            return Status::ORDER_TYPE_RENEWAL;
        }
        if (function_exists('wcs_order_contains_subscription') && wcs_order_contains_subscription($order, 'parent')) {
            return Status::ORDER_TYPE_SUBSCRIPTION;
        }
        return Status::ORDER_TYPE_PAYMENT;
    }

    private function nullableDate($value)
    {
        if (!$value || $value === '0' || strpos((string) $value, '0000-00-00') === 0) {
            return null;
        }
        return $value;
    }

    private function isSubscriptionProduct($product)
    {
        return class_exists('WC_Subscriptions_Product')
            && \WC_Subscriptions_Product::is_subscription($product);
    }

    private function migratableStatuses()
    {
        $statuses = array_keys(wc_get_order_statuses()); // ['wc-pending', ...]

        return array_values(array_filter($statuses, function ($status) {
            return !in_array($status, ['wc-checkout-draft'], true);
        }));
    }

    /**
     * Orders whose status is not registered with WooCommerce right now are
     * never returned by wc_get_orders() with an explicit status list, so they
     * would silently vanish from the migration. Log each one as skipped with
     * the reason so the operator can see and fix it (re-activate the plugin
     * that registered the status, then re-run the orders step).
     */
    private function logUnsupportedStatusOrders()
    {
        global $wpdb;

        $ignore = array_merge($this->migratableStatuses(), ['wc-checkout-draft', 'trash', 'auto-draft', 'draft']);
        $ignore = array_values(array_unique($ignore));
        $in     = implode(',', array_fill(0, count($ignore), '%s'));

        $hpos = class_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil')
            && method_exists('\\Automattic\\WooCommerce\\Utilities\\OrderUtil', 'custom_orders_table_usage_is_enabled')
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        if ($hpos) {
            $sql = "SELECT id, status FROM {$wpdb->prefix}wc_orders WHERE type = 'shop_order' AND status NOT IN ($in)";
        } else {
            $sql = "SELECT ID AS id, post_status AS status FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status NOT IN ($in)";
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above
        $rows = $wpdb->get_results($wpdb->prepare($sql, $ignore));
        if (!$rows) {
            return;
        }

        foreach ($rows as $row) {
            $status = preg_replace('/^wc-/', '', (string) $row->status);
            $this->logFailed((int) $row->id, new \WP_Error(
                'woo_unsupported_status',
                sprintf('Order #%d has status "%s", which is not registered in WooCommerce.', (int) $row->id, $status)
            ));
        }
    }

    private function logFailed($orderId, $error)
    {
        $data    = $error->get_error_data();
        $context = is_array($data) && isset($data['context']) ? $data['context'] : null;

        if ($context === null) {
            $order   = wc_get_order($orderId);
            $context = $order ? $this->orderContext($order) : [];
        }

        MigrationLog::record('_fluent_cart_woocommerce_failed_logs', (string) (int) $orderId, [
            'type'       => 'order',
            'id'         => (int) $orderId,
            'code'       => $error->get_error_code(),
            'error_type' => $error->get_error_code(), // back-compat key
            'message'    => $error->get_error_message(),
            'stage'      => 'order_migration',
            'context'    => $context,
        ]);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::warning('Order #' . $orderId . ' failed: ' . $error->get_error_message());
        }
    }
}
