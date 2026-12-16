<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import SmartSelect from '../../../Components/SmartSelect.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';
import { useMoney } from '../../../composables/useMoney';

const { can } = useCan();
const { money } = useMoney();

const props = defineProps({
    year: { type: Number, required: true },
    month: { type: Number, required: true },
    period_label: { type: String, required: true },
    sub_judul: { type: String, required: true },
    identity: { type: Object, required: true },
    analisis: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const selectedYear = ref(String(props.filters.year));
const selectedMonth = ref(String(props.filters.month));

const monthOptions = [
    { value: '1', label: 'Januari' },
    { value: '2', label: 'Februari' },
    { value: '3', label: 'Maret' },
    { value: '4', label: 'April' },
    { value: '5', label: 'Mei' },
    { value: '6', label: 'Juni' },
    { value: '7', label: 'Juli' },
    { value: '8', label: 'Agustus' },
    { value: '9', label: 'September' },
    { value: '10', label: 'Oktober' },
    { value: '11', label: 'November' },
    { value: '12', label: 'Desember' },
];

const yearOptions = computed(() => {
    const current = new Date().getFullYear();
    const list = [];
    for (let y = current + 1; y >= current - 5; y--) {
        list.push({ value: String(y), label: String(y) });
    }
    return list;
});

function formatPercent(v) {
    return `${Number(v || 0).toFixed(2)}%`;
}

function apply() {
    router.get(
        '/lending/reports/pojk-health',
        { year: selectedYear.value, month: selectedMonth.value },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({ year: selectedYear.value, month: selectedMonth.value });
    return `/lending/reports/pojk-health/pdf?${q.toString()}`;
});

const a = computed(() => props.analisis);

const statusTone = computed(() => {
    const pk = Number(a.value.pk);
    if (pk <= 2) return 'success';
    if (pk === 3) return 'warning';
    return 'error';
});

const kolekColumns = [
    { key: 'name', label: 'Kolektibilitas POJK', class: 'font-medium' },
    { key: 'prosentase', label: '% PPAP', class: 'text-center' },
    { key: 'saldo', label: 'Saldo Pokok (Rp)', class: 'text-right' },
    { key: 'ppap_wajib', label: 'PPAP Wajib (Rp)', class: 'text-right' },
    { key: 'percent_total', label: '% thd Total', class: 'text-right' },
    { key: 'status', label: 'Status', class: 'text-center' },
];

const kolekRows = computed(() =>
    (a.value.kolek_items || []).map((item, i) => {
        const saldo = Number(a.value.sum_kolek_total[i] || 0);
        const total = Number(a.value.sum_kolek_total.reduce((s, v) => s + Number(v || 0), 0));
        return {
            key: item.name,
            name: `${i + 1}. ${item.name}`,
            prosentase: `${Number(item.prosentase)}%`,
            saldo,
            ppap_wajib: saldo * (Number(item.prosentase) / 100),
            percent_total: total > 0 ? formatPercent((saldo / total) * 100) : '0.00%',
            status: i >= 2 ? 'Bermasalah' : 'Baik',
        };
    }),
);

const ratioColumns = [
    { key: 'name', label: 'Rasio', class: 'font-medium' },
    { key: 'value', label: 'Hasil', class: 'text-right' },
    { key: 'batas', label: 'Batas POJK', class: 'text-center' },
    { key: 'score', label: 'Skor', class: 'text-center' },
    { key: 'status', label: 'Status', class: 'text-center' },
];

const ratioRows = computed(() => {
    const v = a.value;
    return [
        {
            key: 'solvabilitas',
            name: 'Rasio Solvabilitas (Aset / Liabilitas)',
            value: formatPercent(v.rasio_solvabilitas),
            batas: 'Min. 110%',
            score: Number(v.skor_permodalan).toFixed(1),
            status: v.rasio_solvabilitas >= 110 ? 'Memenuhi' : 'Tidak Memenuhi',
        },
        {
            key: 'ekuitas',
            name: 'Rasio Ekuitas (Ekuitas / Modal Disetor)',
            value: formatPercent(v.rasio_ekuitas),
            batas: 'Min. 75%',
            score: Number(v.skor_permodalan).toFixed(1),
            status: v.rasio_ekuitas >= 75 ? 'Memenuhi' : 'Tidak Memenuhi',
        },
        {
            key: 'npl',
            name: 'NPL/NPF Neto',
            value: formatPercent(v.rasio_npl_neto),
            batas: 'Maks. 5%',
            score: Number(v.skor_kualitas_aset).toFixed(1),
            status: v.rasio_npl_neto <= 5 ? 'Memenuhi' : 'Tidak Memenuhi',
        },
        {
            key: 'ppap',
            name: 'Coverage PPAP (Cadangan / PPAP Wajib)',
            value: formatPercent(v.ppap_coverage),
            batas: 'Min. 100%',
            score: Number(v.skor_kualitas_aset).toFixed(1),
            status: v.ppap_coverage >= 100 ? 'Memenuhi' : 'Tidak Memenuhi',
        },
        {
            key: 'manajemen',
            name: 'Manajemen (Kualitatif)',
            value: 'Kualitatif',
            batas: 'Baik',
            score: Number(v.skor_manajemen).toFixed(1),
            status: 'Asumsi Normal',
        },
        {
            key: 'roa',
            name: 'ROA (Laba / Aset)',
            value: formatPercent(v.roa),
            batas: 'Positif',
            score: Number(v.skor_rentabilitas).toFixed(1),
            status: v.roa >= 0.5 ? 'Baik' : 'Perlu Perhatian',
        },
        {
            key: 'likuiditas',
            name: 'Kas & Setara Kas / Liabilitas Lancar',
            value: formatPercent(v.rasio_likuiditas),
            batas: 'Min. 4%',
            score: Number(v.skor_likuiditas).toFixed(1),
            status: v.rasio_likuiditas >= 4 ? 'Memenuhi' : 'Tidak Memenuhi',
        },
    ];
});

const detailColumns = [
    { key: 'loan_id', label: 'Loan ID', class: 'text-center' },
    { key: 'disbursed_at', label: 'Tgl Cair', class: 'text-center' },
    { key: 'group_name', label: 'Kelompok / Desa', class: 'font-medium' },
    { key: 'alokasi', label: 'Alokasi', class: 'text-right' },
    { key: 'saldo_pokok', label: 'Saldo Pokok', class: 'text-right' },
    { key: 'tunggakan_pokok', label: 'Tunggakan Pokok', class: 'text-right' },
    { key: 'months_late', label: 'Bln Tunggak', class: 'text-center' },
    { key: 'kategori_label', label: 'Kolektibilitas', class: 'text-center' },
];

function formatDate(value) {
    if (!value) return '-';
    const parts = String(value).slice(0, 10).split('-');
    if (parts.length !== 3) return value;
    return `${parts[2]}/${parts[1]}/${parts[0].slice(2)}`;
}

const parameters = computed(() => {
    const v = a.value;
    return [
        ['Total Aset', v.total_aset],
        ['Total Liabilitas', v.total_liabilitas],
        ['Kas & Setara Kas', v.kas_setara_kas],
        ['Liabilitas Lancar', v.liabilitas_lancar],
        ['Modal Disetor', v.modal_disetor],
        ['Total Ekuitas', v.total_ekuitas],
        ['Total Outstanding Pinjaman', v.outstanding_pinjaman],
        ['Nilai Pinjaman Bermasalah', v.npl_neto],
        ['Cadangan PPAP Terbentuk', v.cadangan_ppap_terbentuk],
        ['PPAP Wajib Minimum', v.ppap_wajib_minimum],
        ['Pendapatan', v.pendapatan],
        ['Biaya', v.biaya],
        ['Laba Bersih', v.laba_bersih],
    ].map(([label, value], i) => ({ key: label, no: i + 1, label, value }));
});
</script>

<template>
    <Head title="Penilaian Tingkat Kesehatan POJK" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Laporan Keuangan</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Penilaian Tingkat Kesehatan POJK</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Berdasarkan Parameter POJK tentang Penilaian Tingkat Kesehatan Lembaga — {{ sub_judul }}
                    </p>
                </div>
                <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                    <AppButton variant="outline" icon="picture_as_pdf">Cetak PDF</AppButton>
                </a>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Peringkat Komposit</p>
                    <div class="mt-2 flex items-center gap-3">
                        <p class="text-2xl font-medium text-primary">PK {{ a.pk }}</p>
                        <AppBadge :tone="statusTone">{{ a.pk_label }}</AppBadge>
                    </div>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Skor Komposit</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ Number(a.skor_komposit).toFixed(2) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Status Pengawasan</p>
                    <p class="mt-2 text-lg font-medium text-on-surface">{{ a.status_pengawasan_label }}</p>
                </AppCard>
            </div>

            <AppCard padded>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <SmartSelect v-model="selectedYear" label="Tahun" :options="yearOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedMonth" label="Bulan" :options="monthOptions" @update:model-value="apply" />
                </div>
            </AppCard>

            <AppCard>
                <template #header>
                    <p class="font-medium text-on-surface">A. Parameter Keuangan</p>
                </template>
                <div class="divide-y divide-outline-variant/20">
                    <div v-for="p in parameters" :key="p.key" class="flex items-center justify-between py-2 text-sm">
                        <span class="text-on-surface-variant">{{ p.no }}. {{ p.label }}</span>
                        <span class="font-medium text-on-surface">{{ money(p.value) }}</span>
                    </div>
                </div>
            </AppCard>

            <AppCard :padded="false">
                <template #header>
                    <p class="font-medium text-on-surface">B. Analisis Rasio Kuantitatif &amp; Skoring (SEOJK No. 21/SEOJK.06/2015)</p>
                </template>
                <SmartDataTable
                    :rows="ratioRows"
                    :columns="ratioColumns"
                    :pagination="{ current_page: 1, last_page: 1, from: 1, to: ratioRows.length, total: ratioRows.length }"
                    url="/lending/reports/pojk-health"
                    :per-page="15"
                    :per-page-options="[15]"
                    empty-title="Tidak ada rasio"
                >
                    <template #cell-status="{ row }">
                        <AppBadge :tone="row.status === 'Tidak Memenuhi' ? 'error' : 'success-soft'">{{ row.status }}</AppBadge>
                    </template>
                </SmartDataTable>
            </AppCard>

            <AppCard :padded="false">
                <template #header>
                    <p class="font-medium text-on-surface">C. Ringkasan Cadangan PPAP per Kolektibilitas POJK</p>
                </template>
                <SmartDataTable
                    :rows="kolekRows"
                    :columns="kolekColumns"
                    :pagination="{ current_page: 1, last_page: 1, from: 1, to: kolekRows.length, total: kolekRows.length }"
                    url="/lending/reports/pojk-health"
                    :per-page="15"
                    :per-page-options="[15]"
                    empty-title="Tidak ada data kolektibilitas"
                >
                    <template #cell-saldo="{ row }">{{ money(row.saldo) }}</template>
                    <template #cell-ppap_wajib="{ row }">{{ money(row.ppap_wajib) }}</template>
                    <template #cell-status="{ row }">
                        <AppBadge :tone="row.status === 'Bermasalah' ? 'error' : 'success-soft'">{{ row.status }}</AppBadge>
                    </template>
                </SmartDataTable>
            </AppCard>

            <AppCard>
                <template #header>
                    <p class="font-medium text-on-surface">D. Status Pengawasan</p>
                </template>
                <div class="space-y-3 text-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <AppBadge :tone="statusTone">{{ a.status_pengawasan_label }}</AppBadge>
                        <span class="text-on-surface-variant">{{ a.status_pengawasan_alasan }}</span>
                    </div>
                    <p class="text-xs text-on-surface-variant">
                        Pengawasan Intensif: PK 4 atau Rasio Ekuitas 50% s.d. &lt; 75% atau NPL Neto &gt; 5% s.d. &lt; 25%.
                        Pengawasan Khusus: PK 5 atau Rasio Ekuitas &lt; 50% atau NPL Neto &ge; 25%.
                    </p>
                </div>
            </AppCard>

            <AppCard>
                <template #header>
                    <p class="font-medium text-on-surface">E. Rekomendasi Perbaikan</p>
                </template>
                <div class="space-y-4">
                    <div v-for="(rek, idx) in a.rekomendasi" :key="idx" class="rounded-xl border border-outline-variant/40 p-3">
                        <p class="text-sm font-medium text-on-surface">{{ idx + 1 }}. {{ rek.aspek }}: {{ rek.temuan }}</p>
                        <p class="mt-1 text-xs text-on-surface-variant">{{ rek.perbaikan }}</p>
                    </div>
                </div>
            </AppCard>

            <AppCard :padded="false">
                <template #header>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <p class="font-medium text-on-surface">F. Lampiran Kolektibilitas Detail POJK</p>
                        <AppBadge tone="error-soft">NPL Neto {{ formatPercent(a.rasio_npl_neto) }}</AppBadge>
                    </div>
                </template>
                <SmartDataTable
                    :rows="a.kolek_detail"
                    :columns="detailColumns"
                    :pagination="{ current_page: 1, last_page: 1, from: 1, to: a.kolek_detail.length, total: a.kolek_detail.length }"
                    url="/lending/reports/pojk-health"
                    :per-page="15"
                    :per-page-options="[15]"
                    empty-title="Tidak ada pinjaman"
                >
                    <template #cell-disbursed_at="{ row }">{{ formatDate(row.disbursed_at) }}</template>
                    <template #cell-alokasi="{ row }">{{ money(row.alokasi) }}</template>
                    <template #cell-saldo_pokok="{ row }">{{ money(row.saldo_pokok) }}</template>
                    <template #cell-tunggakan_pokok="{ row }">{{ money(row.tunggakan_pokok) }}</template>
                </SmartDataTable>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
