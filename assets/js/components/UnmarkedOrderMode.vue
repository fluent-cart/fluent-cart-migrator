<template>
    <div class="fct-card fct-card-border">
        <div class="fct-card-header">
            <div class="flex-1">
                <h2 class="fct-card-header-title">{{ __('Orders with no saved mode') }}</h2>
            </div>
        </div>
        <div class="fct-card-body">
            <fct-skeleton v-if="loading" animated :rows="1" />
            <template v-else>
                <div v-if="error" class="fct-alert fct-alert-error fct-migrator-alert">
                    <div class="fct-alert-icon"><DynamicIcon name="CrossCircle"/></div>
                    <div class="fct-alert-content">{{ error }}</div>
                </div>
                <div v-if="testModeWarning" class="fct-alert fct-alert-warning fct-migrator-alert">
                    <div class="fct-alert-icon"><DynamicIcon name="Warning"/></div>
                    <div class="fct-alert-content">{{ testModeWarning }}</div>
                </div>
                <fct-choice
                    type="radio"
                    :aria-label="__('Orders with no saved mode')"
                    :model-value="asLive"
                    :options="options"
                    :disabled="busy"
                    @update:model-value="save"
                />
            </template>
        </div>
    </div>
</template>

<script>
import { __, _n, sprintf, i18nMixin } from '../i18n.js';
import { apiRequest } from '../api.js';
import { DynamicIcon } from '@fluent-cart/ui';

export default {
    mixins: [i18nMixin],
    name: 'UnmarkedOrderMode',
    components: {
        DynamicIcon: DynamicIcon
    },
    data: function () {
        return {
            loading: true,
            busy: false,
            asLive: null,
            testModeGateways: [],
            error: ''
        };
    },
    computed: {
        testModeWarning: function () {
            var gateways = this.testModeGateways;
            if (this.asLive !== false || !gateways.length) {
                return '';
            }
            return sprintf(_n('%s is in test mode.', '%s are in test mode.', gateways.length), gateways.join(', ')) + ' ' +
                __('Orders with no saved mode will import as test and stay test. For real orders, choose Import as live.');
        },
        options: function () {
            return [
                { value: false, label: __('Use current gateway setting') },
                { value: true, label: __('Import as live') }
            ];
        }
    },
    mounted: function () {
        this.run(apiRequest('GET', 'woo-unmarked-orders')).finally(() => {
            this.loading = false;
        });
    },
    methods: {
        save: function (asLive) {
            this.run(apiRequest('POST', 'woo-unmarked-orders', { as_live: asLive }));
        },
        run: function (request) {
            this.busy = true;
            this.error = '';
            return request.then((data) => {
                this.asLive = data.as_live;
                this.testModeGateways = data.test_mode_gateways;
            }).catch((e) => {
                this.error = e.message;
            }).finally(() => {
                this.busy = false;
            });
        }
    }
};
</script>
