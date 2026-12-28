<template>
    <div class="fct-card fct-card-border">
        <div class="fct-card-header">
            <div class="flex-1">
                <h2 class="fct-card-header-title">{{ __('Orders with no saved mode') }}</h2>
                <p class="fct-card-header-text">{{ __('Orders with a saved mode keep it.') }}</p>
            </div>
        </div>
        <div class="fct-card-body">
            <fct-skeleton v-if="loading" animated :rows="1" />
            <template v-else>
                <div v-if="error" class="fct-alert fct-alert-error fct-migrator-alert">
                    <div class="fct-alert-icon"><DynamicIcon name="CrossCircle"/></div>
                    <div class="fct-alert-content">
                        {{ error }}
                        <fct-button size="small" :disabled="busy" @click="retry">{{ __('Retry') }}</fct-button>
                    </div>
                </div>
                <div v-if="testModeWarning" class="fct-alert fct-alert-warning fct-migrator-alert">
                    <div class="fct-alert-icon"><DynamicIcon name="Warning"/></div>
                    <div class="fct-alert-content">{{ testModeWarning }}</div>
                </div>
                <fct-choice
                    v-if="asLive !== null"
                    type="radio"
                    :aria-label="__('Orders with no saved mode')"
                    :model-value="asLive"
                    :options="options"
                    :disabled="busy || disabled"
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

// One request at a time, also across a remount (Back, then Continue): a read
// must not overtake a save still in flight.
var queue = Promise.resolve();

export default {
    mixins: [i18nMixin],
    name: 'UnmarkedOrderMode',
    components: {
        DynamicIcon: DynamicIcon
    },
    props: {
        disabled: { type: Boolean, default: false }
    },
    emits: ['ready'],
    data: function () {
        return {
            loading: true,
            busy: false,
            asLive: null,
            testModeGateways: [],
            otherOrdersTest: false,
            error: ''
        };
    },
    computed: {
        ready: function () {
            return !this.busy && !this.error && this.asLive !== null;
        },
        testModeWarning: function () {
            var gateways = this.testModeGateways;
            if (this.asLive !== false || !gateways.length) {
                return '';
            }
            var warning = sprintf(_n(
                '%s is in test mode. Its orders with no saved mode will import as test and stay test. If they are real orders, choose Import these as live.',
                '%s are in test mode. Their orders with no saved mode will import as test and stay test. If they are real orders, choose Import these as live.',
                gateways.length
            ), gateways.join(', '));

            return this.otherOrdersTest
                ? warning + ' ' + __('Orders from methods with no test or live setting, such as bank transfer or cash, will import as test too.')
                : warning;
        },
        options: function () {
            return [
                { value: false, label: __('Use current gateway setting') },
                { value: true, label: __('Import these as live') }
            ];
        }
    },
    watch: {
        ready: {
            immediate: true,
            handler: function (ready) {
                this.$emit('ready', ready);
            }
        }
    },
    mounted: function () {
        this.run('GET');
    },
    methods: {
        save: function (asLive) {
            this.run('POST', { as_live: asLive });
        },
        retry: function () {
            this.run(...this.lastRequest);
        },
        run: function (method, data) {
            this.lastRequest = [method, data];
            this.busy = true;
            this.error = '';
            queue = queue.then(() => apiRequest(method, 'woo-unmarked-orders', data)).then((data) => {
                this.asLive = data.as_live;
                this.testModeGateways = data.test_mode_gateways;
                this.otherOrdersTest = data.other_orders_test;
            }).catch((e) => {
                this.error = e.message;
            }).finally(() => {
                this.busy = false;
                this.loading = false;
            });
        }
    }
};
</script>
