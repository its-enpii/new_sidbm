<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppBadge from '../Components/AppBadge.vue';
import AppButton from '../Components/AppButton.vue';
import AppCard from '../Components/AppCard.vue';
import AppEmptyState from '../Components/AppEmptyState.vue';
import AppModal from '../Components/AppModal.vue';
import TrendBarChart from '../Components/TrendBarChart.vue';
import AuthenticatedLayout from '../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../composables/useCan';

const props = defineProps({
    unitName: { type: String, default: null },
    as_of: { type: String, required: true },
    cards: { type: Array, required: true },
    legacy_cards: { type: Array, required: true },
    installment_today: { type: Object, required: true },
    income_expense_trend: { type: Array, required: true },
    pipeline: { type: Array, required: true },
    recent_journals: { type: Array, required: true },
    counts: { type: Object, required: true },
    pipeline_modal: { type: Object, default: null },
    pipeline_modal_key: { type: String, default: null },
});

const money = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
const numberFmt = new Intl.NumberFormat('id-ID');
const { can } = useCan();

function formatValue(card) {
    if (card.format === 'money') return money.format(Math.round(Number(card.value || 0)));
    return numberFmt.format(Number(card.value || 0));
}

function formatMoney(value) {
    return money.format(Math.round(Number(value || 0)));
}

function formatDate(value) {
    if (!value) return '—';
    const d = new Date(`${value}T00:00:00`);
    if (Number.isNaN(d.getTime())) return value;
    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
}

const chartTrend = computed(() => props.income_expense_trend.map((row) => ({
    key: row.key,
    label: row.label,
    disbursed: Number(row.income || 0),
    collected: Number(row.expense || 0),
    profit: Number(row.profit || 0),
})));
const pipelineTotal = computed(() => props.pipeline.reduce((sum, row) => sum + Number(row.count || 0), 0));

const pendingKey = ref(null);
const open = ref(false);

function hasPipelineQuery() {
    if (typeof window === 'undefined') return false;
    return new URL(window.location.href).searchParams.has('pipeline');
}

function syncOpenFromServer() {
    if (props.pipeline_modal_key !== null && props.pipeline_modal !== null && hasPipelineQuery()) {
        open.value = true;
        pendingKey.value = null;
    }
}

watch(() => [props.pipeline_modal_key, props.pipeline_modal], () => {
    syncOpenFromServer();
}, { immediate: true });

function openPipeline(stage) {
    pendingKey.value = stage.key ?? stage.status;
    router.get('/dashboard', { pipeline: pendingKey.value }, {
        preserveState: true,
        preserveScroll: true,
        only: ['pipeline_modal', 'pipeline_modal_key'],
        onFinish: () => {
            if (props.pipeline_modal_key === null) pendingKey.value = null;
        },
    });
}

function closePipeline() {
    open.value = false;
    pendingKey.value = null;
    if (typeof document !== 'undefined') {
        document.body.style.overflow = '';
    }
    if (typeof window !== 'undefined') {
        const url = new URL(window.location.href);
        if (url.searchParams.has('pipeline')) {
            url.searchParams.delete('pipeline');
            window.history.replaceState({}, '', url.toString());
        }
    }
    router.get('/dashboard', {}, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
        only: ['pipeline_modal', 'pipeline_modal_key'],
        onFinish: () => {
            if (props.pipeline_modal_key === null) pendingKey.value = null;
        },
    });
}

function amountForRow(row) {
    if (row.allocated_amount !== null && row.allocated_amount !== undefined) return row.allocated_amount;
    if (row.verification_amount !== null && row.verification_amount !== undefined) return row.verification_amount;
    if (row.proposed_amount !== null && row.proposed_amount !== undefined) return row.proposed_amount;
    return row.principal_amount;
}

function dateForRow(row) {
    return row.disbursed_at ?? row.funded_at ?? row.verified_at ?? row.proposed_at ?? null;
}

const statusLabels = {
    draft: 'Proposal',
    verified: 'Verifikasi',
    waiting: 'Menunggu cair',
    approved: 'Disetujui',
    active: 'Aktif',
    disbursed: 'Cair',
    unfeasible: 'Tidak Layak',
    tidak_layak: 'Tidak Layak',
    rejected: 'Ditolak',
    written_off: 'Dihapus',
};

const statusTones = {
    draft: 'neutral',
    verified: 'info-soft',
    waiting: 'warning-soft',
    approved: 'primary-soft',
    active: 'success-soft',
    disbursed: 'success-soft',
    unfeasible: 'error-soft',
    tidak_layak: 'error-soft',
    rejected: 'error-soft',
    written_off: 'error-soft',
};

function statusLabel(status) {
    return statusLabels[status] || status;
}

function statusTone(status) {
    return statusTones[status] || 'neutral';
}

const UNFEASIBLE_STAGE_KEYS = ['tidak_layak', 'unfeasible'];

function isUnfeasibleStage(stage) {
    return UNFEASIBLE_STAGE_KEYS.includes(stage.key) || UNFEASIBLE_STAGE_KEYS.includes(stage.status);
}

const sourceLabel = {
    loan: 'Pinjaman',
    installment: 'Angsuran',
    manual: 'Manual',
    general: 'Umum',
};
</script>

<template>
    <Head title="Dashboard" />
    <AuthenticatedLayout :unit-name="unitName">
        <div class="mx-auto max-w-7xl space-y-6">
            <section class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
                <div>
                    <h1 class="text-2xl font-medium text-primary">
                        {{ unitName || 'Dashboard' }}
                    </h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Data per {{ formatDate(as_of) }} · {{ counts.active_loans }} pinjaman aktif · {{ counts.members }} anggota
                    </p>
                </div>
                <Link v-if="can('journals.create')" href="/accounting/journal-entries/create">
                    <AppButton variant="secondary" size="compact" icon="receipt_long">Catat transaksi</AppButton>
                </Link>
            </section>

            <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="KPI utama">
                <AppCard v-for="card in legacy_cards" :key="card.key" bordered>
                    <div class="flex items-start justify-between gap-3">
                        <p class="text-sm font-medium text-on-surface-variant">{{ card.label }}</p>
                        <AppBadge v-if="card.tone === 'error'" tone="error">Perhatian</AppBadge>
                    </div>
                    <p class="mt-3 flex flex-wrap items-baseline gap-x-2 gap-y-1">
                        <span class="text-2xl font-medium tabular-nums" :class="card.tone === 'error' ? 'text-error' : 'text-primary'">
                            {{ formatValue(card) }}
                        </span>
                        <span class="text-sm font-medium text-on-surface-variant">{{ card.unit }}</span>
                    </p>
                    <div class="mt-3 flex min-h-6 flex-wrap items-center gap-2">
                        <template v-for="meta in card.meta" :key="meta.label">
                            <AppBadge v-if="meta.tone" :tone="meta.tone">
                                <template v-if="meta.value !== null">{{ formatValue(meta) }} </template>{{ meta.label }}
                            </AppBadge>
                            <p v-else class="text-sm text-on-surface-variant">
                                <span class="font-medium tabular-nums text-on-surface">{{ formatValue(meta) }}</span>
                                {{ meta.label }}
                            </p>
                        </template>
                    </div>
                </AppCard>
            </section>

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
                <AppCard>
                    <template #header>
                        <div>
                            <h2 class="text-base font-medium text-primary">Angsuran Hari Ini</h2>
                            <p class="text-sm text-on-surface-variant">{{ installment_today.count }} angsuran jatuh tempo</p>
                        </div>
                    </template>

                    <div class="divide-y divide-outline-variant">
                        <div
                            v-for="component in installment_today.components"
                            :key="component.key"
                            class="flex items-center justify-between gap-4 py-2.5 first:pt-0 last:pb-0"
                        >
                            <span class="text-sm text-on-surface-variant">{{ component.label }}</span>
                            <span class="text-sm font-medium tabular-nums text-primary">{{ formatMoney(component.amount) }}</span>
                        </div>
                    </div>

                    <div class="mt-4 flex items-center justify-between gap-4 border-t border-outline-variant pt-3">
                        <span class="text-sm font-medium text-on-surface">Total Angsuran</span>
                        <span class="text-lg font-medium tabular-nums text-primary">{{ formatMoney(installment_today.total) }}</span>
                    </div>
                </AppCard>

                <AppCard class="xl:col-span-2">
                    <template #header>
                        <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
                            <div>
                                <h2 class="text-base font-medium text-primary">Pendapatan dan Beban</h2>
                                <p class="text-sm text-on-surface-variant">Tren 12 bulan terakhir</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <AppBadge tone="primary-soft">Pendapatan</AppBadge>
                                <AppBadge tone="neutral">Beban</AppBadge>
                                <AppBadge tone="warning-soft">Laba</AppBadge>
                            </div>
                        </div>
                    </template>

                    <div class="pt-2">
                        <TrendBarChart
                            :data="chartTrend"
                            :series-labels="['Pendapatan', 'Beban', 'Laba']"
                            aria-label="Tren pendapatan, beban, dan laba 12 bulan"
                            caption="Tren 12 bulan pendapatan, beban, dan laba"
                        />
                    </div>
                </AppCard>
            </div>

            <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
                <AppCard class="xl:col-span-1">
                    <template #header>
                        <div>
                            <h2 class="text-base font-medium text-primary">Pipeline Pinjaman</h2>
                            <p class="text-sm text-on-surface-variant">{{ pipelineTotal }} pinjaman</p>
                        </div>
                        <AppBadge tone="primary">{{ pipelineTotal }}</AppBadge>
                    </template>

                    <div class="space-y-2">
                        <AppButton
                            v-for="stage in pipeline"
                            :key="stage.status"
                            :variant="isUnfeasibleStage(stage) && stage.count > 0 ? 'danger' : 'secondary'"
                            class="!min-h-10 !w-full !justify-between !rounded-lg !px-3 !py-2 !text-left"
                            @click="openPipeline(stage)"
                        >
                            <span class="min-w-0">
                                <span class="block truncate" :class="isUnfeasibleStage(stage) && stage.count > 0 ? 'text-on-error' : 'text-primary'">{{ stage.label }}</span>
                                <span class="block truncate text-xs" :class="isUnfeasibleStage(stage) && stage.count > 0 ? 'text-on-error/80' : 'text-on-surface-variant'">{{ formatMoney(stage.amount) }}</span>
                            </span>
                            <span class="shrink-0 text-sm font-medium">{{ stage.count }}</span>
                        </AppButton>
                    </div>
                </AppCard>

                <AppCard class="xl:col-span-2">
                    <template #header>
                        <div>
                            <h2 class="text-base font-medium text-primary">Jurnal Terbaru</h2>
                            <p class="text-sm text-on-surface-variant">{{ recent_journals.length }} entri terakhir</p>
                        </div>
                        <Link v-if="can('journals.view')" href="/accounting/journals">
                            <AppButton variant="ghost" size="compact">Lihat semua</AppButton>
                        </Link>
                    </template>

                    <div v-if="recent_journals.length" class="max-h-[28rem] divide-y divide-outline-variant overflow-y-auto">
                        <article v-for="row in recent_journals" :key="row.row_id" class="py-3 first:pt-0 last:pb-0">
                            <div class="flex items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-primary">{{ row.journal_number || `#${row.row_id}` }}</p>
                                    <p class="mt-0.5 truncate text-[13px] text-on-surface-variant">{{ row.description || '—' }}</p>
                                </div>
                                <p class="shrink-0 text-sm font-medium tabular-nums text-primary">{{ formatMoney(row.amount) }}</p>
                            </div>
                            <div class="mt-2 flex items-center gap-2 text-xs text-on-surface-variant">
                                <AppBadge tone="neutral">{{ sourceLabel[row.source_type] || row.source_type || '—' }}</AppBadge>
                                <span>{{ formatDate(row.transaction_date) }}</span>
                            </div>
                        </article>
                    </div>
                    <AppEmptyState v-else icon="receipt_long" title="Belum ada transaksi" description="Transaksi tercatat akan muncul di sini." />
                </AppCard>
            </div>
        </div>

        <AppModal
            :model-value="open"
            :title="`Pinjaman · ${pipeline_modal?.label ?? ''}`"
            size="lg"
            @update:model-value="(value) => { if (!value) closePipeline(); }"
        >
            <div v-if="pipeline_modal" class="space-y-3">
                <p class="text-sm text-on-surface-variant">
                    Menampilkan {{ pipeline_modal.rows.length }} dari {{ pipeline_modal.total }} pinjaman pada tahap {{ pipeline_modal.label }}.
                </p>

                <div v-if="pipeline_modal.rows.length" class="max-h-[60vh] divide-y divide-outline-variant overflow-y-auto rounded-lg border border-outline-variant">
                    <article v-for="row in pipeline_modal.rows" :key="row.row_id" class="p-3">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link
                                    :href="`/lending/loans/${row.row_id}`"
                                    class="block truncate text-sm font-medium text-primary hover:underline"
                                >
                                    {{ row.group_name }}
                                </Link>
                                <p v-if="row.group_address" class="mt-0.5 truncate text-xs text-on-surface-variant">{{ row.group_address }}</p>
                            </div>
                            <AppBadge :tone="statusTone(row.status)">{{ statusLabel(row.status) }}</AppBadge>
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-on-surface-variant">
                            <span>{{ formatDate(dateForRow(row)) }}</span>
                            <span class="tabular-nums">{{ formatMoney(amountForRow(row)) }}</span>
                            <span v-if="row.principal_remaining > 0" class="tabular-nums">Sisa {{ formatMoney(row.principal_remaining) }}</span>
                        </div>
                    </article>
                </div>

                <AppEmptyState
                    v-else
                    icon="inbox"
                    title="Belum ada pinjaman"
                    :description="`Tidak ada pinjaman pada tahap ${pipeline_modal.label}.`"
                />

                <p v-if="pipeline_modal.total > pipeline_modal.limit" class="text-xs text-on-surface-variant">
                    Preview terbatas {{ pipeline_modal.limit }} baris.
                </p>
            </div>

            <template #footer>
                <Link
                    v-if="pipeline_modal_key && can('loans.view')"
                    :href="pipeline_modal_key === 'tidak_layak' ? '/lending/reports/tidak-layak' : `/lending/loans?tab=${pipeline_modal_key}`"
                >
                    <AppButton variant="secondary" icon="open_in_new">Lihat semua</AppButton>
                </Link>
                <AppButton variant="primary" @click="closePipeline">Tutup</AppButton>
            </template>
        </AppModal>
    </AuthenticatedLayout>
</template>
