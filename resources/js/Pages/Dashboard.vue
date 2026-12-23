<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppBadge from '../Components/AppBadge.vue';
import AppButton from '../Components/AppButton.vue';
import AppCard from '../Components/AppCard.vue';
import AppEmptyState from '../Components/AppEmptyState.vue';
import TrendBarChart from '../Components/TrendBarChart.vue';
import AuthenticatedLayout from '../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../composables/useCan';

const props = defineProps({
    unitName: { type: String, default: null },
    as_of: { type: String, required: true },
    legacy_cards: { type: Array, required: true },
    income_expense_trend: { type: Array, required: true },
    recent_journals: { type: Array, required: true },
    counts: { type: Object, required: true },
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

const summaryCards = computed(() => props.legacy_cards.slice(0, 6));

const chartTrend = computed(() => props.income_expense_trend.map((row) => ({
    key: row.key,
    label: row.label,
    disbursed: Number(row.income || 0),
    collected: Number(row.expense || 0),
    profit: Number(row.profit || 0),
})));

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
                        Periode {{ formatDate(as_of) }} · {{ counts.active_loans }} pinjaman aktif · {{ counts.members }} anggota
                    </p>
                </div>
                <Link v-if="can('journals.create')" href="/accounting/journal-entries/create">
                    <AppButton variant="secondary" size="compact" icon="receipt_long">Jurnal Umum</AppButton>
                </Link>
            </section>

            <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="KPI utama">
                <AppCard v-for="card in summaryCards" :key="card.key" bordered>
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
                    <div v-if="card.meta.length" class="mt-3 flex min-h-6 flex-wrap items-center gap-2">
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

            <AppCard>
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

            <AppCard>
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
                <AppEmptyState v-else icon="receipt_long" title="Data tidak ditemukan" description="Sepertinya belum ada data yang tersedia untuk ditampilkan saat ini." />
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
