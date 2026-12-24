<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppBadge from '../Components/AppBadge.vue';
import AppButton from '../Components/AppButton.vue';
import AppCard from '../Components/AppCard.vue';
import AppDatePicker from '../Components/AppDatePicker.vue';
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
    tagihan_due_date: { type: String, required: true },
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
const dueDate = ref(props.tagihan_due_date);
const detailTab = ref('kelompok');
const detailTabs = computed(() => selectedKpi.value?.key === 'pemanfaat'
    ? [{ key: 'kelompok', label: 'Kelompok' }, { key: 'pemanfaat', label: 'Pemanfaat' }]
    : ['proposal', 'unfeasible'].includes(selectedKpi.value?.key)
        ? [{ key: 'proposal', label: 'Proposal' }, { key: 'verifikasi', label: 'Verifikasi' }, { key: 'waiting', label: 'Waiting' }, { key: 'tidak_layak', label: 'Tidak Layak' }]
        : [{ key: 'hari_ini', label: 'Hari Ini' }, { key: 'menunggak', label: 'Menunggak' }, { key: 'tagihan', label: 'Tagihan' }]);
const kpiModalTitle = computed(() => selectedKpi.value?.key === 'pemanfaat'
    ? 'Pinjaman Aktif'
    : ['proposal', 'unfeasible'].includes(selectedKpi.value?.key) ? 'Pinjaman' : 'Jatuh Tempo');
const selectedRows = computed(() => {
    if (selectedKpi.value?.key === 'pemanfaat') return props.kpi_details.pemanfaat?.[detailTab.value]?.rows || [];
    if (['proposal', 'unfeasible'].includes(selectedKpi.value?.key)) return props.kpi_details.pinjaman?.[detailTab.value]?.rows || [];
    return props.kpi_details.jatuh_tempo?.[detailTab.value]?.rows || [];
});
function detailCount(key) {
    if (selectedKpi.value?.key === 'pemanfaat') return props.kpi_details.pemanfaat?.[key]?.total || 0;
    if (['proposal', 'unfeasible'].includes(selectedKpi.value?.key)) return props.kpi_details.pinjaman?.[key]?.total || 0;
    return props.kpi_details.jatuh_tempo?.[key]?.total || 0;
}
const guideLabels = ['Tarik & Setor Bank', 'Penerimaan Angsuran', 'Pencairan Pinjaman', 'Pengajuan Pinjaman', 'Pembayaran Beban', 'Pembelian Tunai', 'Pembelian Secara Tempo', 'Penjualan Tunai', 'Penjualan Secara Tempo', 'Pendapatan Lainnya', 'Beban Lainnya', 'Koreksi Jurnal', 'Pemindahbukuan', 'Setoran Modal', 'Penarikan Modal', 'Penerimaan Piutang', 'Pembayaran Hutang'];

function openKpi(card) {
    selectedKpi.value = card;
    detailTab.value = card.key === 'pemanfaat' ? 'kelompok' : card.key === 'proposal' ? 'proposal' : card.key === 'due_today' ? 'hari_ini' : 'tidak_layak';
    showKpi.value = true;
}

function previewTagihan() {
    router.get('/dashboard', { due_date: dueDate.value }, { preserveState: true, preserveScroll: true, replace: true });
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
                <p>Pahami Panduan Transaksi SI DBM untuk meminimalisir kesalahan input jurnal. Klik disini untuk melihat panduan lengkap 17 jenis transaksi.</p>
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
                        <div><h2 class="text-base font-medium text-primary">Angsuran Hari Ini</h2><p class="text-sm text-on-surface-variant">{{ formatDate(installment_today.date) }}</p></div>
                        <div class="flex flex-wrap justify-end gap-2">
                            <AppButton variant="ghost" size="compact" @click="showInstallments = true">Detail Angsuran</AppButton>
                        </div>
                    </div>
                </template>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <div v-for="item in installment_today.breakdown" :key="item.key" class="min-w-0"><p class="truncate text-xs text-on-surface-variant">{{ item.label }}</p><p class="mt-1 text-sm font-medium tabular-nums text-primary">{{ formatMoney(item.amount) }}</p></div>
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

            <AppModal v-model="showKpi" :title="kpiModalTitle" size="lg">
                <template v-if="selectedKpi?.key === 'pemanfaat'">
                <AppTabs v-model="detailTab" :items="detailTabs.map((item) => ({ ...item, badge: detailCount(item.key) }))" inline aria-label="Detail Pinjaman Aktif" />
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-left text-sm"><thead><tr class="border-b border-outline-variant text-on-surface-variant"><template v-if="detailTab === 'kelompok'"><th class="px-3 py-2">Kelompok</th><th class="px-3 py-2">Alamat</th><th class="px-3 py-2">Pinjaman</th><th class="px-3 py-2 text-right">Alokasi</th></template><template v-else><th class="px-3 py-2">NIK</th><th class="px-3 py-2">Nama Anggota</th><th class="px-3 py-2">Alamat</th><th class="px-3 py-2">Kelompok</th><th class="px-3 py-2 text-right">Alokasi</th></template></tr></thead><tbody><tr v-for="row in selectedRows" :key="row.row_id" class="border-b border-outline-variant"><template v-if="detailTab === 'kelompok'"><td class="px-3 py-2">{{ row.group_name || '—' }}</td><td class="px-3 py-2">{{ row.alamat || '—' }}</td><td class="px-3 py-2">{{ row.loan_number || `#${row.row_id}` }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.allocation) }}</td></template><template v-else><td class="px-3 py-2">{{ row.nik || '—' }}</td><td class="px-3 py-2">{{ row.nama_anggota || row.borrower || '—' }}</td><td class="px-3 py-2">{{ row.alamat || '—' }}</td><td class="px-3 py-2">{{ row.group_name || '—' }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.allocation) }}</td></template></tr></tbody></table>
                    <AppEmptyState v-if="!selectedRows.length" icon="inbox" title="Data tidak ditemukan" description="Belum ada data untuk tenant ini." />
                </div>
                <template #footer><AppButton variant="secondary" @click="showKpi = false">Tutup</AppButton></template>
                </template>

                <template v-else-if="['proposal', 'unfeasible'].includes(selectedKpi?.key)">
                <AppTabs v-model="detailTab" :items="detailTabs.map((item) => ({ ...item, badge: detailCount(item.key) }))" inline aria-label="Detail KPI" />
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-left text-sm"><thead><tr class="border-b border-outline-variant text-on-surface-variant"><th class="px-3 py-2">Tanggal</th><th class="px-3 py-2">No Pinjaman</th><th class="px-3 py-2">Kelompok/Anggota</th><th class="px-3 py-2">Anggota</th><th class="px-3 py-2 text-right">Total</th></tr></thead><tbody><tr v-for="row in selectedRows" :key="row.row_id" class="border-b border-outline-variant"><td class="px-3 py-2">{{ formatDate(row.date) }}</td><td class="px-3 py-2">{{ row.loan_number || `#${row.row_id}` }}</td><td class="px-3 py-2">{{ row.group_name || row.borrower || '—' }}</td><td class="px-3 py-2">{{ row.nama_anggota || '—' }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.principal_amount || row.amount) }}</td></tr></tbody></table>
                    <AppEmptyState v-if="!selectedRows.length" icon="inbox" title="Data tidak ditemukan" description="Belum ada data untuk tenant ini." />
                </div>
                <template #footer><AppButton variant="secondary" @click="showKpi = false">Tutup</AppButton></template>
                </template>

                <template v-else-if="selectedKpi?.key === 'due_today'">
                <AppTabs v-model="detailTab" :items="detailTabs.map((item) => ({ ...item, badge: detailCount(item.key) }))" inline aria-label="Detail Jatuh Tempo" />
                <p v-if="detailTab === 'tagihan'" class="mt-3 text-sm text-on-surface-variant">Kirim Whatsapp Tagihan berdasarkan tanggal jatuh tempo. Pastikan nomor HP kelompok dapat menerima pesan Whatsapp.</p>
                <div v-if="detailTab === 'tagihan'" class="mt-3 flex flex-wrap items-end gap-3"><AppDatePicker v-model="dueDate" label="Tgl Jatuh Tempo" /><AppButton variant="secondary" size="compact" @click="previewTagihan">Preview</AppButton><Link v-if="can('messages.send')" :href="`/settings/whatsapp?tab=billing&due_date=${dueDate}`"><AppButton variant="secondary" size="compact">Kirim Pesan</AppButton></Link></div>
                <div class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-left text-sm"><thead><tr class="border-b border-outline-variant text-on-surface-variant"><th class="px-3 py-2">No Pinjaman</th><th class="px-3 py-2">Jatuh Tempo</th><th class="px-3 py-2">Nama</th><th class="px-3 py-2 text-right">{{ detailTab === 'tagihan' ? 'Tagihan Pokok' : 'Tunggakan Pokok' }}</th><th class="px-3 py-2 text-right">{{ detailTab === 'tagihan' ? 'Tagihan Jasa' : 'Tunggakan Jasa' }}</th><th class="px-3 py-2 text-right">Total</th><th class="px-3 py-2">Telepon</th></tr></thead><tbody><tr v-for="row in selectedRows" :key="row.row_id" class="border-b border-outline-variant"><td class="px-3 py-2">{{ row.loan_number || `#${row.row_id}` }}</td><td class="px-3 py-2">{{ formatDate(row.due_date) }}</td><td class="px-3 py-2">{{ row.group_name || row.borrower || '—' }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(detailTab === 'tagihan' ? row.tagihan_pokok : row.tunggakan_pokok) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(detailTab === 'tagihan' ? row.tagihan_jasa : row.tunggakan_jasa) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.amount) }}</td><td class="px-3 py-2">{{ row.phone || '—' }}</td></tr></tbody></table>
                    <AppEmptyState v-if="!selectedRows.length" icon="inbox" title="Data tidak ditemukan" description="Belum ada data untuk tenant ini." />
                </div>
                <template #footer><AppButton variant="secondary" @click="showKpi = false">Tutup</AppButton></template>
                </template>
            </AppModal>

            <AppModal v-model="showInstallments" title="Detail Angsuran Hari Ini" size="lg">
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr class="border-b border-outline-variant text-on-surface-variant"><th class="px-3 py-2">Jenis</th><th class="px-3 py-2 text-right">SPP</th><th class="px-3 py-2 text-right">UEP</th><th class="px-3 py-2 text-right">PL</th></tr></thead><tbody><tr v-for="row in (installment_today.detail?.rows || [])" :key="row.key" class="border-b border-outline-variant"><td class="px-3 py-2">{{ row.label }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.spp) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.uep) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ formatMoney(row.pl) }}</td></tr></tbody></table></div>
                <template #footer><AppButton variant="secondary" @click="showInstallments = false">Tutup</AppButton></template>
            </AppModal>

            <AppModal v-model="showGuide" title="Panduan Transaksi" size="lg"><ol class="grid gap-2 text-sm text-on-surface-variant sm:grid-cols-2"><li v-for="(label, index) in guideLabels" :key="label">{{ index + 1 }}. {{ label }}</li></ol></AppModal>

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
