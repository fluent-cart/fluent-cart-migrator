<template>
    <div class="fct-card fct-card-border">
        <div class="fct-card-header">
            <div class="flex-1">
                <h2 class="fct-card-header-title">{{ __('WooPayments Saved Cards (optional)') }}</h2>
                <p class="fct-card-header-text">{{ __('Only for stores that charged subscriptions with WooPayments. Upload the card mapping CSV from your Stripe card copy. Mapped cards renew automatically; other WooPayments subscriptions renew by invoice.') }}</p>
            </div>
        </div>
        <div class="fct-card-body">
            <fct-skeleton v-if="loading" animated :rows="1" />
            <template v-else>
                <div v-if="error" class="fct-alert fct-alert-error fct-migrator-alert">
                    <div class="fct-alert-icon"><DynamicIcon name="CrossCircle"/></div>
                    <div class="fct-alert-content">{{ error }}</div>
                </div>
                <p>{{ sprintf(_n('%s card mapped.', '%s cards mapped.', count), count) }}</p>
                <p>
                    <input type="file" accept=".csv,text/csv" :disabled="busy" @change="onFile" />
                    <fct-button v-if="count > 0" size="small" :disabled="busy" @click="clear">{{ __('Clear') }}</fct-button>
                </p>
            </template>
        </div>
    </div>
</template>

<script>
import { i18nMixin } from '../i18n.js';
import { apiRequest } from '../api.js';
import { DynamicIcon } from '@fluent-cart/ui';

export default {
    mixins: [i18nMixin],
    name: 'StripeCardMap',
    components: {
        DynamicIcon: DynamicIcon
    },
    data: function () {
        return {
            loading: true,
            busy: false,
            count: 0,
            error: ''
        };
    },
    mounted: function () {
        this.run(apiRequest('GET', 'woo-stripe-card-map')).finally(() => {
            this.loading = false;
        });
    },
    methods: {
        onFile: function (event) {
            var file = event.target.files && event.target.files[0];
            if (!file) return;
            var form = new FormData();
            form.append('file', file);
            this.run(apiRequest('POST', 'woo-stripe-card-map', form)).finally(function () {
                event.target.value = '';
            });
        },
        clear: function () {
            this.run(apiRequest('DELETE', 'woo-stripe-card-map'));
        },
        run: function (request) {
            this.busy = true;
            this.error = '';
            return request.then((data) => {
                this.count = data.count || 0;
            }).catch((e) => {
                this.error = e.message;
            }).finally(() => {
                this.busy = false;
            });
        }
    }
};
</script>
