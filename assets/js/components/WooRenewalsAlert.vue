<template>
    <!-- Not dismissable: shown until Woo has no pending actions for migrated subscriptions -->
    <div class="fct-alert fct-migrator-alert" :class="wcsActive ? 'fct-alert-warning' : 'fct-alert-info'">
        <div class="fct-alert-icon"><DynamicIcon :name="wcsActive ? 'Warning' : 'InformationFill'"/></div>
        <div class="fct-alert-content">
            <strong class="fct-alert-heading">{{ wcsActive ? __('WooCommerce may also charge migrated subscriptions') : __('WooCommerce renewals still queued') }}</strong>
            {{ message }}
            <p v-if="wcsActive">{{ __('After you check FluentCart, deactivate WooCommerce Subscriptions. It can schedule them again.') }}</p>
            <p>
                <fct-button size="small" :type="wcsActive ? 'warning' : 'info'" :loading="stopping" :disabled="stopping" @click="$emit('stop')">
                    {{ wcsActive ? __('Stop WooCommerce renewals') : __('Clear WooCommerce renewals') }}
                </fct-button>
            </p>
        </div>
    </div>
</template>

<script>
import { _n, sprintf, i18nMixin } from '../i18n.js';
import { DynamicIcon } from '@fluent-cart/ui';

export default {
    mixins: [i18nMixin],
    name: 'WooRenewalsAlert',
    components: {
        DynamicIcon: DynamicIcon
    },
    props: {
        count: { type: Number, required: true },
        wcsActive: { type: Boolean, default: false },
        stopping: { type: Boolean, default: false }
    },
    emits: ['stop'],
    computed: {
        message: function () {
            var count = this.count;
            if (!this.wcsActive) {
                /* translators: %d: number of migrated subscriptions */
                return sprintf(_n('%d migrated subscription still has renewals queued in WooCommerce. WooCommerce Subscriptions is off, so they will not run. Clear them in case you turn it back on.', '%d migrated subscriptions still have renewals queued in WooCommerce. WooCommerce Subscriptions is off, so they will not run. Clear them in case you turn it back on.', count), count);
            }
            /* translators: %d: number of migrated subscriptions */
            return sprintf(_n('%d migrated subscription still has renewals queued in WooCommerce. FluentCart bills it now, so stop the WooCommerce renewals to avoid charging the customer twice.', '%d migrated subscriptions still have renewals queued in WooCommerce. FluentCart bills them now, so stop the WooCommerce renewals to avoid charging customers twice.', count), count);
        }
    }
};
</script>
