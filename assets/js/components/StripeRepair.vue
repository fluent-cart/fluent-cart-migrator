<template>
    <div class="setting-wrap fct-migrator">
        <div class="fct-setting-header">
            <div class="fct-setting-header-content">
                <button type="button" class="fct-setting-menu-toggle" :aria-label="__('Toggle settings navigation')" @click="toggleSettingsMenu">
                    <DynamicIcon name="Window" />
                </button>
                <h3 class="fct-setting-head-title">{{ __('Repair Subscriptions') }}</h3>
            </div>
        </div>

        <div class="setting-wrap-inner">
            <div class="fct-card fct-card-border">
                <div class="fct-card-header">
                    <div class="flex-1">
                        <h2 class="fct-card-header-title">{{ __('Stripe automatic renewals') }}</h2>
                        <p class="fct-card-header-text">{{ __('Links saved Stripe cards to migrated WooCommerce subscriptions so renewals charge automatically. Nothing changes until you click Apply.') }}</p>
                    </div>
                </div>
                <div class="fct-card-body">
                    <div v-if="error" class="fct-alert fct-alert-error fct-migrator-alert">
                        <div class="fct-alert-icon"><DynamicIcon name="CrossCircle"/></div>
                        <div class="fct-alert-content">{{ error }}</div>
                    </div>
                    <fct-input
                        :label="__('Skip these subscription IDs (comma-separated)')"
                        :model-value="exclude"
                        :disabled="busy"
                        @update:model-value="onExcludeChange"
                    />
                    <p v-if="busy && progress">{{ progress }}</p>
                </div>
                <div class="fct-card-footer fct-migrator-actions">
                    <fct-button type="primary" :loading="busy && !applying" :disabled="busy" @click="runPreview">{{ __('Preview') }}</fct-button>
                    <fct-button v-if="rows.length" :disabled="busy" @click="downloadCsv">{{ __('Download CSV') }}</fct-button>
                    <fct-button v-if="previewDone && convertIds.length" type="danger" :loading="applying" :disabled="busy" @click="showConfirm = true">
                        {{ sprintf(_n('Apply to %s subscription', 'Apply to %s subscriptions', convertIds.length), convertIds.length) }}
                    </fct-button>
                </div>
            </div>

            <div v-if="rows.length" class="fct-card fct-card-border">
                <div class="fct-card-header">
                    <div class="flex-1">
                        <h2 class="fct-card-header-title">{{ __('Preview') }}</h2>
                        <p class="fct-card-header-text">{{ sprintf(__('%1$s will convert, %2$s skipped.'), convertIds.length, rows.length - convertIds.length) }}</p>
                    </div>
                </div>
                <div class="fct-card-body">
                    <fct-table :data="rows" row-key="id">
                        <fct-table-column :label="__('FC #')" width="70">
                            <template #default="{ row }">#{{ row.id }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Woo #')" width="70">
                            <template #default="{ row }">#{{ row.wc_sub_id }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Customer')" min-width="170">
                            <template #default="{ row }">{{ row.customer || '-' }}<br>{{ row.email }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Amount')" min-width="90">
                            <template #default="{ row }"><span class="fct-nowrap">{{ row.amount }}</span></template>
                        </fct-table-column>
                        <fct-table-column :label="__('Next billing')" min-width="100">
                            <template #default="{ row }"><span class="fct-nowrap">{{ (row.next_billing_date || '').slice(0, 10) || '-' }}</span></template>
                        </fct-table-column>
                        <fct-table-column :label="__('Card')" min-width="130">
                            <template #default="{ row }">{{ row.method || '-' }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Mode')" width="70">
                            <template #default="{ row }">{{ row.mode || '-' }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Open invoices')" min-width="100">
                            <template #default="{ row }">{{ invoiceList(row) }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Result')" min-width="180">
                            <template #default="{ row }">
                                <span v-if="row.verdict === 'convert'" class="badge success small">{{ __('Convert') }}</span>
                                <template v-else><span class="badge warning small">{{ __('Skip') }}</span><br>{{ row.reason }}</template>
                            </template>
                        </fct-table-column>
                    </fct-table>
                </div>
            </div>

            <div v-if="results.length" class="fct-card fct-card-border">
                <div class="fct-card-header">
                    <div class="flex-1">
                        <h2 class="fct-card-header-title">{{ __('Result') }}</h2>
                        <p class="fct-card-header-text">{{ sprintf(__('%1$s converted, %2$s skipped.'), convertedCount, results.length - convertedCount) }}</p>
                    </div>
                </div>
                <div class="fct-card-body">
                    <fct-table :data="results" row-key="id">
                        <fct-table-column :label="__('FC #')" width="70">
                            <template #default="{ row }">#{{ row.id }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Customer')" min-width="160">
                            <template #default="{ row }">{{ row.customer || '-' }}</template>
                        </fct-table-column>
                        <fct-table-column :label="__('Result')" min-width="260">
                            <template #default="{ row }">
                                <span v-if="row.status === 'converted'" class="badge success small">{{ __('Converted') }}</span>
                                <span v-else class="badge warning small">{{ __('Skipped') }}</span><br>{{ row.reason }}
                            </template>
                        </fct-table-column>
                    </fct-table>
                </div>
            </div>
        </div>

        <ConfirmModal
            v-if="showConfirm"
            :title="__('Apply repair')"
            :message="sprintf(_n('Switch %s subscription to automatic Stripe renewal?', 'Switch %s subscriptions to automatic Stripe renewal?', convertIds.length), convertIds.length)"
            :confirm-text="__('Apply')"
            @confirm="runApply"
            @cancel="showConfirm = false"
        />
    </div>
</template>

<script>
import { __, sprintf, i18nMixin } from '../i18n.js';
import { apiRequest } from '../api.js';
import { DynamicIcon } from '@fluent-cart/ui';
import ConfirmModal from './ConfirmModal.vue';

var BATCH = 20;

export default {
    mixins: [i18nMixin],
    name: 'StripeRepair',
    components: {
        DynamicIcon: DynamicIcon,
        ConfirmModal: ConfirmModal
    },
    data: function () {
        return {
            exclude: '1231',
            rows: [],
            previewDone: false,
            results: [],
            busy: false,
            applying: false,
            progress: '',
            showConfirm: false,
            error: ''
        };
    },
    computed: {
        convertIds: function () {
            return this.rows.filter(function (row) {
                return row.verdict === 'convert';
            }).map(function (row) {
                return row.id;
            });
        },
        convertedCount: function () {
            return this.results.filter(function (row) {
                return row.status === 'converted';
            }).length;
        }
    },
    methods: {
        toggleSettingsMenu: function () {
            var sidebar = document.querySelector('.fct-settings-nav-container');
            var overlay = document.querySelector('.fct-settings-menu-overlay');
            if (sidebar) sidebar.classList.toggle('is-nav-open');
            if (overlay) overlay.classList.toggle('is-overlay-open');
        },
        onExcludeChange: function (value) {
            this.exclude = value;
            this.rows = [];
            this.previewDone = false;
            this.results = [];
        },
        excludeParam: function () {
            return String(this.exclude || '').split(',').map(function (id) {
                return parseInt(id.trim(), 10);
            }).filter(function (id) {
                return id > 0;
            }).join(',');
        },
        runPreview: async function () {
            this.busy = true;
            this.error = '';
            this.rows = [];
            this.previewDone = false;
            this.results = [];
            var offset = 0;
            var rows = [];
            try {
                while (offset !== null) {
                    var data = await apiRequest('GET', 'stripe-repair/preview?exclude=' + encodeURIComponent(this.excludeParam()) + '&offset=' + offset + '&limit=' + BATCH);
                    rows = rows.concat(data.rows || []);
                    this.progress = sprintf(__('Checked %1$s of %2$s.'), rows.length, data.total || 0);
                    offset = data.next_offset === null || data.next_offset === undefined ? null : data.next_offset;
                }
                this.rows = rows;
                this.previewDone = true;
            } catch (e) {
                this.error = e.message;
            } finally {
                this.busy = false;
                this.progress = '';
            }
        },
        runApply: async function () {
            this.showConfirm = false;
            this.busy = true;
            this.applying = true;
            this.error = '';
            var ids = this.convertIds.slice();
            var results = [];
            try {
                for (var i = 0; i < ids.length; i += BATCH) {
                    var data = await apiRequest('POST', 'stripe-repair/apply', {
                        ids: ids.slice(i, i + BATCH),
                        exclude: this.excludeParam()
                    });
                    results = results.concat(data.results || []);
                    this.progress = sprintf(__('Processed %1$s of %2$s.'), results.length, ids.length);
                }
            } catch (e) {
                this.error = e.message;
            } finally {
                this.results = results;
                this.rows = [];
                this.previewDone = false;
                this.busy = false;
                this.applying = false;
                this.progress = '';
            }
        },
        invoiceList: function (row) {
            if (!row.open_invoices || !row.open_invoices.length) {
                return '-';
            }
            return row.open_invoices.map(function (order) {
                return order.invoice_no || ('#' + order.id);
            }).join(', ');
        },
        downloadCsv: function () {
            var self = this;
            var header = ['fc_subscription_id', 'wc_subscription_id', 'customer', 'email', 'amount', 'next_billing_date', 'status', 'payment_method', 'stripe_customer', 'mode', 'open_invoices', 'verdict', 'reason'];
            var lines = [header.join(',')];
            this.rows.forEach(function (row) {
                lines.push([
                    row.id, row.wc_sub_id, row.customer, row.email, row.amount, row.next_billing_date, row.status,
                    row.method, row.customer_id, row.mode, self.invoiceList(row), row.verdict, row.reason
                ].map(function (cell) {
                    var text = String(cell === null || cell === undefined ? '' : cell);
                    // A cell starting with = + - @ runs as a formula in spreadsheet apps.
                    if (/^[=+\-@]/.test(text)) {
                        text = "'" + text;
                    }
                    return '"' + text.replace(/"/g, '""') + '"';
                }).join(','));
            });
            var url = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv' }));
            var link = document.createElement('a');
            link.href = url;
            link.download = 'stripe-repair-preview.csv';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
            URL.revokeObjectURL(url);
        }
    }
};
</script>
