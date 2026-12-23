<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppBadge from '../Components/AppBadge.vue';
import AppButton from '../Components/AppButton.vue';
import AppCard from '../Components/AppCard.vue';
import AppEmptyState from '../Components/AppEmptyState.vue';
import AppModal from '../Components/AppModal.vue';
import AppTabs from '../Components/AppTabs.vue';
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
    installment_today: { type: Object, required: true },
    kpi_details: { type: Object, required: true },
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
const selectedKpi = ref(null);
const showKpi = ref(false);
const showInstallments = ref(false);
const showGuide = ref(false);
const detailTabs = [
    { key: 'pemanfaat', label: 'Pemanfaat' },
    { key: 'proposal', label: 'Proposal' },
    { key: 'due_today', label: 'Jatuh Tempo' },
    { key: 'unfeasible', label: 'Tidak Layak' },
];
const detailTab = ref('pemanfaat');
const selectedRows = computed(() => props.kpi_details[detailTab.value] || []);

function openKpi(card) {
    selectedKpi.value = card;
    detailTab.value = card.key === 'due_today' ? 'due_today' : card.key === 'unfeasible' ? 'unfeasible' : card.key;
    showKpi.value = true;
}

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

            <div class="flex flex-col justify-between gap-3 rounded-xl border border-primary/20 bg-primary-container/40 px-4 py-3 text-sm text-on-surface sm:flex-row sm:items-center">
                <p>Panduan transaksi membantu Anda mencatat transaksi sesuai alur operasional koperasi.</p>
                <AppButton variant="secondary" size="compact" @click="showGuide = true">Buka Panduan</AppButton>
            </div>

            <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="KPI utama">
                <AppCard v-for="card in summaryCards" :key="card.key" bordered role="button" tabindex="0" :data-kpi="card.key" @click="openKpi(card)" @keydown.enter="openKpi(card)" @keydown.space.prevent="openKpi(card)">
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
                    <div class="flex items-start justify-between gap-3">
                        <div><h2 class="text-base font-medium text-primary">Angsuran Hari Ini</h2><p class="text-sm text-on-surface-variant">{{ formatDate(installment_today.date) }} · {{ installment_today.count }} baris</p></div>
                        <div class="flex flex-wrap justify-end gap-2">
                            <Link v-if="can('messages.send')" :href="`/settings/whatsapp?tab=billing&due_date=${installment_today.date}`">
                                <AppButton variant="ghost" size="compact">Kirim Tagihan</AppButton>
                            </Link>
                            <AppButton variant="ghost" size="compact" @click="showInstallments = true">Detail Angsuran</AppButton>
                        </div>
                    </div>
                </template>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <div v-for="item in installment_today.components" :key="item.key" class="min-w-0"><p class="truncate text-xs text-on-surface-variant">{{ item.label }}</p><p class="mt-1 text-sm font-medium tabular-nums text-primary">{{ formatMoney(item.amount) }}</p></div>
                </div>
                <div class="mt-4 flex items-center justify-between border-t border-outline-variant pt-3 text-sm"><span>Total Angsuran</span><span class="font-medium tabular-nums text-primary">{{ formatMoney(installment_today.total) }}</span></div>
            </AppCard>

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

            <AppModal v-model="showKpi" :title="selectedKpi?.label || 'Detail KPI'" size="lg">
                <AppTabs v-model="detailTab" :items="detailTabs" inline aria-label="Detail KPI" />
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-left text-sm"><thead><tr class="border-b border-outline-variant text-on-surface-variant"><th class="px-3 py-2">Nomor</th><th class="px-3 py-2">Status</th><th class="px-3 py-2 text-right">Pokok</th></tr></thead><tbody><tr v-for="row in selectedRows" :key="row.row_id" class="border-b border-outline-variant"><td class="px-3 py-2">{{ row.loan_number || `#${row.row_id}` }}</td><td class="px-3 py-2">{{ row.status }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.principal_amount) }}</td></tr></tbody></table>
                    <AppEmptyState v-if="!selectedRows.length" icon="inbox" title="Data tidak ditemukan" description="Belum ada data untuk tenant ini." />
                </div>
            </AppModal>

            <AppModal v-model="showInstallments" title="Detail Angsuran" size="lg">
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr class="border-b border-outline-variant text-on-surface-variant"><th class="px-3 py-2">Komponen</th><th class="px-3 py-2 text-right">Pokok</th><th class="px-3 py-2 text-right">Jasa</th><th class="px-3 py-2 text-right">Sisa</th></tr></thead><tbody><tr v-for="item in installment_today.components" :key="item.key" class="border-b border-outline-variant"><td class="px-3 py-2">{{ item.label }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(item.due) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ item.component === 'interest' ? formatMoney(item.due) : '—' }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(item.outstanding) }}</td></tr></tbody></table></div>
            </AppModal>

            <AppModal v-model="showGuide" title="Panduan Transaksi" size="lg"><p class="text-sm text-on-surface-variant">Gunakan menu transaksi untuk mencatat jurnal umum, pinjaman, dan angsuran. Pilih jenis transaksi yang sesuai agar laporan tenant tetap akurat.</p></AppModal>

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
