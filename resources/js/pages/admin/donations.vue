<template>
    <main>
        <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden">
            <AdminPageHeader
                :title="t('admin.allDonations')"
                :subtitle="t('admin.allDonationsSubtitle')"
                :card="true"
            />

            <!-- Filters -->
            <div class="px-4 sm:px-6 py-3 border-b border-gray-100">
                <div class="flex flex-col sm:flex-row gap-3">
                    <AdminSearchInput
                        v-model="searchQuery"
                        :placeholder="t('admin.searchDonorPlaceholder')"
                    />
                    <select
                        v-model="filterMethod"
                        class="flex-1 sm:flex-initial px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none bg-white"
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
                    <select
                        v-model="filterStatus"
                        class="flex-1 sm:flex-initial px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none bg-white"
                    >
                        <option value="">{{ t('admin.allStatus') }}</option>
                        <option value="completed">{{ t('admin.completed') }}</option>
                        <option value="pending">{{ t('report.pending') }}</option>
                        <option value="refunded">{{ t('report.refunded') }}</option>
                        <option value="expired">{{ t('admin.expired') }}</option>
                        <option value="failed">{{ t('admin.failed') }}</option>
                    </select>
                    <div class="flex flex-col sm:flex-row gap-3">
                        <div class="flex-1 w-full sm:w-auto">
                            <input
                                v-model="fromDate"
                                type="date"
                                :max="toDate || undefined"
                                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                                @keydown="blockDateTyping"
                            />
                        </div>
                        <div class="flex-1 w-full sm:w-auto">
                            <input
                                v-model="toDate"
                                type="date"
                                :min="fromDate || undefined"
                                class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                                @keydown="blockDateTyping"
                            />
                        </div>
                        <Button
                            variant="primary"
                            :text="t('common.apply')"
                            width="auto"
                            @click="loadPage(1)"
                        />
                    </div>
                </div>
            </div>

            <LoadingSpinner v-if="loading" :text="t('admin.loadingDonations')" />
            <template v-else>
                <div class="px-4 sm:px-6 py-4">
                    <AdminTable
                        :columns="columns"
                        :rows="donations"
                        row-key="id"
                        :empty-text="t('admin.noDonations')"
                    >
                        <template #cell-payment_method="{ row }">
                            <AdminBadge
                                :variant="methodVariant(row.payment_method)"
                                :text="methodLabel(row.payment_method)"
                            />
                        </template>
                        <template #cell-donor="{ row }">
                            <div>
                                <span class="font-medium text-sm">{{ row.user }}</span>
                                <span v-if="row.email" class="block text-xs text-gray-400">{{
                                    row.email
                                }}</span>
                            </div>
                        </template>
                        <template #cell-amount="{ row }"
                            >{{ row.currency || 'USD' }}
                            {{ Number(row.amount).toFixed(2) }}</template
                        >
                        <template #cell-status="{ row }">
                            <div
                                class="inline-flex w-fit"
                                @mouseenter="showStatusTooltip($event, row)"
                                @mouseleave="hideStatusTooltip"
                            >
                                <AdminBadge
                                    :variant="displayStatusVariant(row)"
                                    :text="displayStatusLabel(row)"
                                    class="cursor-help"
                                />
                            </div>
                        </template>
                        <template #cell-distributionStatus="{ row }">
                            <AdminBadge
                                v-if="row.distribution_status"
                                :variant="distributionVariant(row.distribution_status)"
                                :text="distributionLabel(row.distribution_status)"
                            />
                            <span v-else class="text-xs text-gray-400">—</span>
                        </template>
                        <template #cell-date="{ row }"
                            ><span class="text-gray-500 text-xs">{{
                                formatDateUTC(row.date_raw || row.date)
                            }}</span></template
                        >
                        <template #cell-paymentId="{ row }">
                            <span class="text-xs text-gray-400 font-mono">{{
                                row.payment_id || row.gateway_reference || '—'
                            }}</span>
                        </template>
                        <template #cell-article="{ row }">
                            <template v-if="row.article">
                                <NuxtLink
                                    :to="
                                        row.formula_url ||
                                        `/article?title=${encodeURIComponent(row.article.slug)}`
                                    "
                                    class="text-indigo-600 hover:text-indigo-800 font-medium text-sm underline"
                                >
                                    {{ row.article.title }}
                                </NuxtLink>
                            </template>
                            <span v-else class="text-xs text-gray-400">—</span>
                        </template>
                        <template #cell-action="{ row }">
                            <button
                                class="text-indigo-600 hover:text-indigo-800 font-medium text-xs"
                                @click="openDetail(row)"
                            >
                                {{ t('common.view') }}
                            </button>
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

        <DonationDetailModal
            v-model="showDetail"
            :donation="selectedDonation"
            :formula-url="selectedFormulaUrl"
        />

        <div
            v-if="statusTooltip.visible && statusTooltip.row"
            class="pointer-events-none fixed z-50 w-56 rounded-lg border border-gray-200 bg-white p-3 text-xs shadow-lg"
            :style="{ top: `${statusTooltip.top}px`, left: `${statusTooltip.left}px` }"
        >
            <p class="mb-2 font-semibold text-gray-800">{{ t('report.paymentDetails') }}</p>
            <div class="flex justify-between gap-3 text-gray-600">
                <span>{{ t('report.amount') }}</span>
                <span class="font-medium text-gray-800">{{
                    formatAmount(statusTooltip.row.amount)
                }}</span>
            </div>
            <div class="mt-1 flex justify-between gap-3 text-gray-600">
                <span>{{ t('report.transactionCost') }}</span>
                <span class="font-medium text-amber-600">
                    {{
                        statusTooltip.row.gateway_fee !== null &&
                        statusTooltip.row.gateway_fee !== undefined
                            ? `−${formatAmount(statusTooltip.row.gateway_fee)}`
                            : '—'
                    }}
                </span>
            </div>
            <div class="mt-1 flex justify-between gap-3 text-gray-600">
                <span>{{ t('report.netPayable') }}</span>
                <span class="font-medium text-gray-800">
                    {{
                        statusTooltip.row.net_amount !== null &&
                        statusTooltip.row.net_amount !== undefined
                            ? formatAmount(statusTooltip.row.net_amount)
                            : '—'
                    }}
                </span>
            </div>
            <div
                v-if="statusTooltip.row.refund_amount"
                class="mt-1 flex justify-between gap-3 text-gray-600"
            >
                <span>{{ t('report.refunded') }}</span>
                <span class="font-medium text-amber-600">{{
                    formatAmount(statusTooltip.row.refund_amount)
                }}</span>
            </div>
        </div>
    </main>
</template>

<script setup>
    import { ref, onMounted, watch } from 'vue'
    import { useI18n } from 'vue-i18n'
    import { adminService } from '~/services/adminService'
    import { useToastify } from '~/composables/useToastify'
    import { formatDateUTC } from '~/utils/dateFormatUTC'
    import DonationDetailModal from '~/components/admin/DonationDetailModal.vue'
    import AdminSearchInput from '~/components/admin/AdminSearchInput.vue'
    import { usePaymentMethods } from '~/composables/usePaymentMethods'

    const { notifyError } = useToastify()

    const selectedDonation = ref(null)
    const selectedFormulaUrl = ref('')
    const showDetail = ref(false)

    function openDetail(row) {
        selectedDonation.value = row
        selectedFormulaUrl.value = row.formula_url || ''
        showDetail.value = true
    }

    const statusTooltip = ref({ visible: false, top: 0, left: 0, row: null })

    function showStatusTooltip(event, row) {
        const rect = event.currentTarget.getBoundingClientRect()
        const tooltipWidth = 224
        const left = Math.min(Math.max(8, rect.left), window.innerWidth - tooltipWidth - 8)
        statusTooltip.value = { visible: true, top: rect.bottom + 8, left, row }
    }

    function hideStatusTooltip() {
        statusTooltip.value.visible = false
    }

    const { t } = useI18n()
    const { allMethods, loadPaymentMethods, loadAdminMethods, methodLabel, methodVariant } =
        usePaymentMethods()
    definePageMeta({ layout: 'admin', middleware: ['auth', 'admin'] })

    const donations = ref([])
    const meta = ref({ currentPage: 1, lastPage: 1, total: 0 })
    const loading = ref(true)
    const searchQuery = ref('')
    const filterStatus = ref('')
    const filterMethod = ref('')
    const fromDate = ref('')
    const toDate = ref('')

    const columns = [
        { key: 'date', label: t('admin.date') },
        { key: 'donor', label: t('admin.donor') },
        { key: 'payment_method', label: t('admin.paymentMethod') },
        { key: 'amount', label: t('admin.amount') },
        { key: 'status', label: t('admin.paymentStatus'), thClass: 'whitespace-nowrap' },
        {
            key: 'distributionStatus',
            label: t('admin.distributionStatus'),
            thClass: 'whitespace-nowrap',
        },
        { key: 'paymentId', label: t('admin.paymentId') },
        { key: 'article', label: t('admin.article') },
        { key: 'action', label: t('admin.action') },
    ]

    function statusVariant(status) {
        if (status === 'completed' || status === 'succeeded') return 'success'
        if (status === 'pending') return 'warning'
        if (status === 'refunded') return 'amber'
        return 'danger'
    }

    function displayStatusVariant(row) {
        if (row.refund_status === 'partial') return 'amber'
        return statusVariant(row.status)
    }

    function displayStatusLabel(row) {
        if (row.refund_status === 'partial') return t('report.partiallyRefunded')
        return row.status
    }

    const usdFormatter = new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
    })
    const formatAmount = (amount) => usdFormatter.format(amount || 0)

    const distributionVariants = {
        distributed: 'success',
        partial: 'amber',
        pending: 'warning',
    }

    const distributionVariant = (status) => distributionVariants[status] || 'warning'

    const distributionLabels = {
        distributed: 'admin.distributed',
        // Short label: the full phrase made the badge unnecessarily wide.
        partial: 'admin.partial',
        pending: 'admin.pending',
    }

    const distributionLabel = (status) => t(distributionLabels[status] || 'admin.pending')

    const loadPage = async (page = 1) => {
        if (fromDate.value && toDate.value && fromDate.value > toDate.value) {
            ;[fromDate.value, toDate.value] = [toDate.value, fromDate.value]
        }

        loading.value = true
        try {
            const params = { page, per_page: 15 }
            if (searchQuery.value.trim()) params.search = searchQuery.value.trim()
            if (filterStatus.value) params.status = filterStatus.value
            if (filterMethod.value) params.method = filterMethod.value
            if (fromDate.value) params.from = fromDate.value
            if (toDate.value) params.to = toDate.value

            const res = await adminService.getDonations(params)
            if (res.success) {
                donations.value = res.data
                meta.value = res.meta
            }
        } catch (error) {
            notifyError(error.errors?.[0] || t('admin.failedToLoadDonations'))
        } finally {
            loading.value = false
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
