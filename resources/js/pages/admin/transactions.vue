<template>
    <main>
        <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden">
            <AdminPageHeader
                :title="t('admin.transactions')"
                :subtitle="t('admin.transactionsSubtitle')"
                :card="true"
            >
                <template #actions>
                    <button
                        class="inline-flex items-center gap-2 px-3 py-2 bg-white/20 hover:bg-white/30 text-white text-sm font-medium rounded-lg transition-colors"
                        :disabled="exporting"
                        @click="exportCsv"
                    >
                        <font-awesome-icon :icon="['fas', 'file-invoice-dollar']" class="w-4 h-4" />
                        {{ t('admin.exportCsv') }}
                    </button>
                </template>
            </AdminPageHeader>

            <!-- Summary cards -->
            <div
                class="grid grid-cols-2 lg:grid-cols-4 gap-3 px-4 sm:px-6 py-4 border-b border-gray-100"
            >
                <StatCard
                    :icon="['fas', 'donate']"
                    icon-bg="green"
                    :label="t('admin.totalIncome')"
                    :value="formatAmount(summary.totalIncome)"
                />
                <StatCard
                    :icon="['fas', 'credit-card']"
                    icon-bg="red"
                    :label="t('admin.totalPayouts')"
                    :value="formatAmount(summary.totalPayouts)"
                />
                <StatCard
                    :icon="['fas', 'chart-line']"
                    icon-bg="amber"
                    :label="t('admin.remainingPayable')"
                    :value="formatAmount(summary.remainingPayable)"
                />
                <StatCard
                    :icon="['fas', 'coins']"
                    icon-bg="indigo"
                    :label="t('admin.netInHand')"
                    :value="formatAmount(summary.netInHand)"
                />
            </div>

            <!-- Filters -->
            <div class="px-4 sm:px-6 py-3 border-b border-gray-100">
                <div class="flex flex-col sm:flex-row gap-3">
                    <select
                        v-model="filterType"
                        class="flex-1 sm:flex-initial px-3 py-2 border border-gray-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                    >
                        <option value="">{{ t('admin.allTypes') }}</option>
                        <option value="income">{{ t('admin.income') }}</option>
                        <option value="expense">{{ t('admin.expense') }}</option>
                        <option value="refund">{{ t('admin.refund') }}</option>
                    </select>
                    <select
                        v-model="filterMethod"
                        class="flex-1 sm:flex-initial px-3 py-2 border border-gray-300 rounded-lg text-sm bg-white focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                    >
                        <option value="">{{ t('admin.allMethods') }}</option>
                        <option
                            v-for="method in allMethods"
                            :key="method.code"
                            :value="method.code"
                        >
                            {{ method.label }}
                        </option>
                    </select>
                    <OrganizationSelect
                        :model-value="filterOrg"
                        :placeholder="t('admin.organizationPlaceholder')"
                        :clearable="true"
                        source="local"
                        class="flex-1 min-w-[200px]"
                        @update:model-value="filterOrg = $event"
                        @clear="loadPage(1)"
                    />
                    <input
                        v-model="fromDate"
                        type="date"
                        :max="toDate || undefined"
                        class="flex-1 px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                        @keydown="blockDateTyping"
                    />
                    <input
                        v-model="toDate"
                        type="date"
                        :min="fromDate || undefined"
                        class="flex-1 px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                        @keydown="blockDateTyping"
                    />
                    <Button
                        variant="primary"
                        :text="t('common.apply')"
                        width="auto"
                        @click="loadPage(1)"
                    />
                </div>
            </div>

            <LoadingSpinner v-if="loading" :text="t('admin.loadingTransactions')" />
            <template v-else>
                <div class="px-4 sm:px-6 py-4">
                    <AdminTable :columns="columns" :rows="transactions" row-key="id">
                        <template #cell-date="{ row }">
                            <span class="text-gray-500 text-xs">{{
                                formatDateUTC(row.date_raw || row.date)
                            }}</span>
                        </template>
                        <template #cell-description="{ row }">
                            <div>
                                <p class="text-sm font-medium text-gray-800">
                                    {{ row.description }}
                                </p>
                                <p
                                    v-if="row.type === 'income' && row.article"
                                    class="text-xs text-gray-400"
                                >
                                    {{ t('admin.articleLabel', { title: row.article.title }) }}
                                </p>
                                <p v-if="row.type === 'expense'" class="text-xs text-gray-400">
                                    {{ row.context }}
                                </p>
                            </div>
                        </template>
                        <template #cell-type="{ row }">
                            <AdminBadge
                                :variant="rowTypeVariant(row.type)"
                                :text="rowTypeLabel(row.type)"
                            />
                        </template>
                        <template #cell-amount="{ row }">
                            <span
                                class="font-semibold text-sm"
                                :class="row.type === 'income' ? 'text-green-600' : 'text-red-600'"
                            >
                                {{ row.type === 'income' ? '+' : '−'
                                }}{{ formatAmount(row.amount) }}
                                <span class="text-[10px] uppercase text-gray-400">{{
                                    row.currency
                                }}</span>
                            </span>
                        </template>
                        <!-- Provider-reported payout fee: gross (amount) →
                            fee → net the organization receives. Income rows and
                            not-yet-confirmed payouts have no fee, so those
                            cells stay empty. -->
                        <template #cell-fee="{ row }">
                            <span
                                v-if="row.type === 'expense' && row.fee_amount !== null"
                                class="text-xs text-amber-600"
                            >
                                −{{ formatAmount(row.fee_amount) }}
                                <span class="text-[10px] text-gray-400"
                                    >({{ formatPercent(row.fee_percent) }}%)</span
                                >
                            </span>
                            <span v-else class="text-xs text-gray-300">—</span>
                        </template>
                        <template #cell-net="{ row }">
                            <span
                                v-if="row.type === 'expense' && row.net_amount !== null"
                                class="text-xs font-medium text-gray-700"
                            >
                                {{ formatAmount(row.net_amount) }}
                            </span>
                            <span v-else class="text-xs text-gray-300">—</span>
                        </template>
                        <template #cell-method="{ row }">
                            <span v-if="row.type !== 'expense'" class="text-xs">{{
                                methodLabel(row.method)
                            }}</span>
                            <template v-else>
                                <AdminBadge
                                    :variant="row.payout_type === 'full' ? 'info' : 'amber'"
                                    :text="
                                        row.payout_type === 'full'
                                            ? t('admin.full')
                                            : t('admin.partial')
                                    "
                                />
                            </template>
                        </template>
                        <template #cell-status="{ row }">
                            <span class="text-xs text-gray-500">{{ row.status || '—' }}</span>
                        </template>
                        <template #cell-context="{ row }">
                            <RouterLink
                                v-if="row.type === 'income' && row.article"
                                :to="`/article?title=${encodeURIComponent(row.article.slug)}`"
                                class="text-indigo-600 hover:text-indigo-800 text-xs underline"
                            >
                                {{ t('common.view') }}
                            </RouterLink>
                            <span v-else class="text-xs text-gray-400">—</span>
                        </template>
                    </AdminTable>

                    <div
                        v-if="meta.lastPage > 1"
                        class="px-4 py-3 border-t border-gray-100 flex flex-col sm:flex-row items-center justify-between gap-2"
                    >
                        <span class="text-sm text-gray-500 order-2 sm:order-1">
                            {{
                                t('report.pageOf', {
                                    current: meta.currentPage,
                                    last: meta.lastPage,
                                    total: meta.total,
                                })
                            }}
                        </span>
                        <Pagination
                            :current-page="meta.currentPage"
                            :total-pages="meta.lastPage"
                            @page-change="loadPage"
                        />
                    </div>
                </div>
            </template>
        </div>
    </main>
</template>

<script setup>
    import { onMounted, ref, watch } from 'vue'
    import { useI18n } from 'vue-i18n'
    import AdminBadge from '~/components/admin/AdminBadge.vue'
    import AdminPageHeader from '~/components/admin/AdminPageHeader.vue'
    import AdminTable from '~/components/admin/AdminTable.vue'
    import StatCard from '~/components/admin/StatCard.vue'
    import Button from '~/components/ui/Button.vue'
    import LoadingSpinner from '~/components/ui/LoadingSpinner.vue'
    import Pagination from '~/components/ui/Pagination.vue'
    import { usePaymentMethods } from '~/composables/usePaymentMethods'
    import { useToastify } from '~/composables/useToastify'
    import api from '~/config/apiConfig'
    import { adminService } from '~/services/adminService'
    import { formatDateUTC } from '~/utils/dateFormatUTC'

    const { notifyError } = useToastify()

    const { t } = useI18n()
    const { allMethods, loadPaymentMethods, loadAdminMethods, methodLabel } = usePaymentMethods()
    definePageMeta({ layout: 'admin', middleware: ['auth', 'admin'] })

    const transactions = ref([])
    const meta = ref({ currentPage: 1, lastPage: 1, total: 0 })
    const summary = ref({ totalIncome: 0, totalPayouts: 0, remainingPayable: 0, netInHand: 0 })
    const loading = ref(true)
    const exporting = ref(false)

    const filterType = ref('')
    const filterMethod = ref('')
    const filterOrg = ref('')
    const fromDate = ref('')
    const toDate = ref('')

    const columns = [
        { key: 'date', label: t('admin.date') },
        { key: 'description', label: t('admin.description') },
        { key: 'type', label: t('admin.type') },
        { key: 'amount', label: t('admin.amount') },
        { key: 'fee', label: t('admin.transactionCost') },
        { key: 'net', label: t('admin.payoutNet') },
        { key: 'method', label: t('admin.method') },
        { key: 'status', label: t('admin.status') },
        { key: 'context', label: t('admin.context') },
    ]

    const rowTypeVariant = (type) => {
        if (type === 'income') return 'success'
        if (type === 'refund') return 'amber'
        return 'danger'
    }
    const rowTypeLabel = (type) => {
        if (type === 'income') return t('admin.income')
        if (type === 'refund') return t('admin.refund')
        return t('admin.expense')
    }

    function formatAmount(value) {
        const n = Number(value ?? 0)
        return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    }

    function formatPercent(value) {
        const n = Number(value ?? 0)
        return Number.isFinite(n) ? String(Number(n.toFixed(2))) : '0'
    }

    function buildParams(page) {
        const params = { page, per_page: 15 }
        if (filterType.value) params.type = filterType.value
        if (filterMethod.value) params.method = filterMethod.value
        if (filterOrg.value.trim()) params.org = filterOrg.value.trim()
        if (fromDate.value) params.from = fromDate.value
        if (toDate.value) params.to = toDate.value
        return params
    }

    const loadPage = async (page = 1) => {
        if (fromDate.value && toDate.value && fromDate.value > toDate.value) {
            notifyError(t('admin.invalidDateRange'))
            return
        }
        loading.value = true
        try {
            const params = buildParams(page)
            const [txRes, sumRes] = await Promise.all([
                adminService.getTransactions(params),
                adminService.getTransactionSummary(params),
            ])
            if (txRes.success) {
                transactions.value = txRes.data
                meta.value = txRes.meta
            }
            if (sumRes.success) {
                summary.value = sumRes.data
            }
        } catch (error) {
            notifyError(error.errors?.[0] || t('admin.failedToLoadTransactions'))
        } finally {
            loading.value = false
        }
    }

    async function exportCsv() {
        const params = buildParams(1)
        delete params.page
        delete params.per_page
        exporting.value = true
        try {
            // apiConfig response interceptor unwraps axios responses to the body,
            // so with responseType 'blob' the resolved value IS the Blob.
            const res = await api.get('/admin/transactions/export', {
                params,
                responseType: 'blob',
            })
            const blob = res instanceof Blob ? res : new Blob([res], { type: 'text/csv' })
            const url = URL.createObjectURL(blob)
            const a = document.createElement('a')
            a.href = url
            a.download = `transactions-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '')}.csv`
            document.body.appendChild(a)
            a.click()
            a.remove()
            URL.revokeObjectURL(url)
        } catch (e) {
            const payload = e?.response?.data ?? e?.message
            let message = t('admin.exportFailed')
            if (payload instanceof Blob) {
                try {
                    message = JSON.parse(await payload.text()).message || message
                } catch {
                    // keep generic message
                }
            } else if (typeof payload === 'string' && payload) {
                try {
                    message = JSON.parse(payload).message || message
                } catch {
                    message = payload
                }
            } else if (payload?.message) {
                message = payload.message
            }
            notifyError(message)
        } finally {
            exporting.value = false
        }
    }

    function blockDateTyping(event) {
        if (!['Tab', 'Escape', 'Shift'].includes(event.key)) {
            event.preventDefault()
        }
    }

    watch(fromDate, (value) => {
        if (value && toDate.value && value > toDate.value) {
            toDate.value = value
        }
    })

    watch(toDate, (value) => {
        if (value && fromDate.value && value < fromDate.value) {
            fromDate.value = value
        }
    })

    onMounted(() => {
        loadPaymentMethods()
        loadAdminMethods()
        loadPage()
    })
</script>
