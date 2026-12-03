<template>
    <main class="w-full mx-auto max-w-screen-2xl px-2 sm:px-4 lg:px-6 py-8">
        <PageTitle :title="t('report.title')" />

        <!-- Filters -->
        <div class="bg-white rounded-2xl shadow-lg border border-gray-100 overflow-hidden mb-6">
            <div class="px-6 py-4 bg-linear-to-r from-indigo-600 to-purple-600 text-white">
                <h2 class="text-lg sm:text-xl font-semibold">{{ t('report.filters') }}</h2>
            </div>
            <div class="p-6">
                <div class="flex flex-col sm:flex-row gap-3">
                    <div class="relative flex-1">
                        <font-awesome-icon
                            :icon="['fas', 'search']"
                            class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400"
                        />
                        <input
                            v-model="searchQuery"
                            type="text"
                            :placeholder="t('report.searchPlaceholder')"
                            class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none"
                        />
                    </div>
                    <select
                        v-model="filterStatus"
                        class="flex-1 sm:flex-initial px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none bg-white"
                    >
                        <option value="">{{ t('report.allStatus') }}</option>
                        <option value="completed">{{ t('report.completed') }}</option>
                        <option value="pending">{{ t('report.pending') }}</option>
                        <option value="failed">{{ t('report.failed') }}</option>
                        <option value="refunded">{{ t('report.refunded') }}</option>
                        <option value="expired">{{ t('report.expired') }}</option>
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
        </div>

        <!-- Summary Cards -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-6">
            <div class="bg-white rounded-2xl shadow-lg border border-gray-100 p-5 text-center">
                <p class="text-3xl font-bold text-indigo-600 mb-1">
                    {{ formatAmount(summary.totalDonated) }}
                </p>
                <p class="text-xs sm:text-sm text-gray-500 font-medium">
                    {{ t('report.totalDonated') }}
                </p>
            </div>
            <div class="bg-white rounded-2xl shadow-lg border border-gray-100 p-5 text-center">
                <p class="text-3xl font-bold text-green-600 mb-1">{{ summary.totalDonations }}</p>
                <p class="text-xs sm:text-sm text-gray-500 font-medium">
                    {{ t('report.completedLabel') }}
                </p>
            </div>
            <div class="bg-white rounded-2xl shadow-lg border border-gray-100 p-5 text-center">
                <p class="text-3xl font-bold text-amber-500 mb-1">{{ summary.pendingDonations }}</p>
                <p class="text-xs sm:text-sm text-gray-500 font-medium">
                    {{ t('report.pendingLabel') }}
                </p>
            </div>
            <div class="bg-white rounded-2xl shadow-lg border border-gray-100 p-5 text-center">
                <p class="text-3xl font-bold text-red-500 mb-1">{{ summary.failedDonations }}</p>
                <p class="text-xs sm:text-sm text-gray-500 font-medium">
                    {{ t('report.failedLabel') }}
                </p>
            </div>
        </div>

        <!-- Donations Table -->
        <div class="bg-white rounded-2xl shadow-lg border border-gray-100 overflow-hidden">
            <div class="px-6 py-4 bg-linear-to-r from-indigo-600 to-purple-600 text-white">
                <h2 class="text-lg sm:text-xl font-semibold">{{ t('report.donationHistory') }}</h2>
            </div>

            <LoadingSpinner v-if="loading" :text="t('report.loadingDonations')" />
            <template v-else>
                <AdminTable
                    :columns="columns"
                    :rows="donations"
                    row-key="id"
                    :empty-text="t('report.noDonations')"
                >
                    <template #cell-date="{ row }">
                        <span class="text-gray-600 text-xs whitespace-nowrap">{{
                            formatDateUTC(row.date_raw || row.date)
                        }}</span>
                    </template>
                    <template #cell-payment_method="{ row }">
                        <AdminBadge
                            :variant="methodVariant(row.payment_method)"
                            :text="methodLabel(row.payment_method)"
                        />
                    </template>
                    <template #cell-amount="{ row }">
                        <span class="font-medium text-gray-800">
                            {{ (row.currency || 'USD').toUpperCase() }}
                            {{ Number(row.amount).toFixed(2) }}
                        </span>
                    </template>
                    <template #cell-status="{ row }">
                        <div
                            class="inline-flex w-fit flex-col gap-1"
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
                    <template #cell-paymentId="{ row }">
                        <span class="text-xs text-gray-400 font-mono">{{
                            row.payment_id || '—'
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
    import { userService } from '~/services/userService'
    import { useToastify } from '~/composables/useToastify'
    import { usePaymentMethods } from '~/composables/usePaymentMethods'
    import DonationDetailModal from '~/components/admin/DonationDetailModal.vue'
    import { formatDateUTC } from '~/utils/dateFormatUTC'

    const { notifyError } = useToastify()

    const { t } = useI18n()
    const { loadPaymentMethods, methodLabel, methodVariant } = usePaymentMethods()
    definePageMeta({ middleware: 'auth' })

    const loading = ref(true)
    const donations = ref([])
    const summary = ref({
        totalDonated: 0,
        totalDonations: 0,
        pendingDonations: 0,
        failedDonations: 0,
        byPaymentMethod: [],
    })
    const meta = ref({ currentPage: 1, lastPage: 1, total: 0 })
    const searchQuery = ref('')
    const filterStatus = ref('')
    const fromDate = ref('')
    const toDate = ref('')

    const selectedDonation = ref(null)
    const selectedFormulaUrl = ref('')
    const showDetail = ref(false)

    const statusTooltip = ref({ visible: false, top: 0, left: 0, row: null })

    function showStatusTooltip(event, row) {
        const rect = event.currentTarget.getBoundingClientRect()
        const tooltipWidth = 224
        const left = Math.min(Math.max(8, rect.left), window.innerWidth - tooltipWidth - 8)
        statusTooltip.value = {
            visible: true,
            top: rect.bottom + 8,
            left,
            row,
        }
    }

    function hideStatusTooltip() {
        statusTooltip.value.visible = false
    }

    const columns = [
        { key: 'date', label: t('report.date') },
        { key: 'payment_method', label: t('payment.methodLabel') },
        { key: 'amount', label: t('report.amount') },
        { key: 'status', label: t('report.paymentStatus'), thClass: 'whitespace-nowrap' },
        {
            key: 'distributionStatus',
            label: t('report.distributionStatus'),
            thClass: 'whitespace-nowrap',
        },
        { key: 'paymentId', label: t('report.paymentId') },
        { key: 'article', label: t('report.article') },
        { key: 'action', label: t('report.action') },
    ]

    const usdFormatter = new Intl.NumberFormat('en-US', {
        style: 'currency',
        currency: 'USD',
    })

    const formatAmount = (amount) => usdFormatter.format(amount || 0)

    const statusVariants = {
        completed: 'success',
        succeeded: 'success',
        pending: 'warning',
        refunded: 'amber',
    }

    const statusVariant = (status) => statusVariants[status] || 'danger'

    const displayStatusVariant = (row) => {
        if (row.refund_status === 'partial') return 'amber'
        return statusVariant(row.status)
    }

    const displayStatusLabel = (row) => {
        if (row.refund_status === 'partial') return t('report.partiallyRefunded')
        return row.status
    }

    const distributionVariants = {
        distributed: 'success',
        partial: 'amber',
        pending: 'warning',
    }

    const distributionVariant = (status) => distributionVariants[status] || 'warning'

    const distributionLabels = {
        distributed: 'report.distributed',
        // Short label: the full phrase made the badge unnecessarily wide.
        partial: 'admin.partial',
        pending: 'report.pending',
    }

    const distributionLabel = (status) => t(distributionLabels[status] || 'report.pending')

    function openDetail(row) {
        selectedDonation.value = {
            ...row,
            user: 'You',
            email: row.donor_email,
        }
        selectedFormulaUrl.value = row.formula_url || ''
        showDetail.value = true
    }

    const loadPage = async (page = 1) => {
        // Keep the date range coherent: swap reversed input rather than
        // silently returning an empty report.
        if (fromDate.value && toDate.value && fromDate.value > toDate.value) {
            ;[fromDate.value, toDate.value] = [toDate.value, fromDate.value]
        }

        loading.value = true
        try {
            const params = { page, per_page: 15 }
            if (searchQuery.value.trim()) params.search = searchQuery.value.trim()
            if (filterStatus.value) params.status = filterStatus.value
            if (fromDate.value) params.from = fromDate.value
            if (toDate.value) params.to = toDate.value

            const res = await userService.getDonationReport(params)
            if (res.success) {
                donations.value = res.data.donations
                summary.value = res.data.summary
                meta.value = res.data.meta
            }
        } catch (error) {
            notifyError(error.errors?.[0] || t('report.failedToLoad'))
        } finally {
            loading.value = false
        }
    }

    // Date inputs are picker-only: block manual segment editing while keeping
    // keyboard navigation (Tab/Escape) usable.
    function blockDateTyping(event) {
        if (!['Tab', 'Escape', 'Shift'].includes(event.key)) {
            event.preventDefault()
        }
    }

    // Keep the range coherent even when a date is typed by hand (the native
    // min/max attributes only constrain the picker).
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
        loadPage()
    })
</script>
