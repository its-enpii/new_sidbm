<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppEmptyState from '../../../Components/AppEmptyState.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import SmartSelect from '../../../Components/SmartSelect.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';

const { can } = useCan();

const props = defineProps({
    year: { type: Number, required: true },
    month: { type: Number, required: true },
    period_label: { type: String, required: true },
    sub_judul: { type: String, required: true },
    identity: { type: Object, required: true },
    products: { type: Array, required: true },
    totals: { type: Object, required: true },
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

function formatDate(value) {
    if (!value) return '-';
    const parts = String(value).slice(0, 10).split('-');
    if (parts.length !== 3) return value;
    return `${parts[2]}/${parts[1]}/${parts[0].slice(2)}`;
}

function formatNumber(value) {
    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(Number(value || 0));
}

function apply() {
    router.get(
        '/lending/reports/verifikasi',
        { year: selectedYear.value, month: selectedMonth.value },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({ year: selectedYear.value, month: selectedMonth.value });
    return `/lending/reports/verifikasi/pdf?${q.toString()}`;
});

const columns = [
    { key: 'group_name', label: 'Kelompok - Loan ID.', class: 'font-medium' },
    { key: 'members_count', label: 'Anggota', class: 'text-center' },
    { key: 'verified_at', label: 'Tgl Verifikasi', class: 'text-center' },
    { key: 'tempo_label', label: 'Tempo', class: 'text-center' },
    { key: 'rekom_verifikator', label: 'Rekom Verifikator', class: 'text-right' },
];

function loanRows(village) {
    return (village.loans || []).map((l) => ({
        ...l,
        group_name: `${l.group_name} [${l.ketua}] - ${l.loan_id}`,
        key: l.loan_id,
    }));
}

const paginationFor = (count) => ({ current_page: 1, last_page: 1, from: 1, to: count, total: count });
</script>

<template>
    <Head title="Daftar Verifikasi Pinjaman" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Laporan Piutang</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Daftar Verifikasi Pinjaman</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Daftar pinjaman terverifikasi (belum cair) beserta rekomendasi verifikator — {{ period_label }}
                    </p>
                </div>
                <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                    <AppButton variant="outline" icon="picture_as_pdf">Cetak PDF</AppButton>
                </a>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Pinjaman</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.loans_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Total Verifikasi</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ formatNumber(totals.verifikasi) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Total Anggota</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.members_count }}</p>
                </AppCard>
            </div>

            <AppCard padded>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <SmartSelect v-model="selectedYear" label="Tahun" :options="yearOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedMonth" label="Bulan" :options="monthOptions" @update:model-value="apply" />
                </div>
            </AppCard>

            <AppEmptyState
                v-if="!products.length"
                icon="fact_check"
                title="Tidak ada data"
                :description="`Tidak ditemukan pinjaman terverifikasi pada periode {{ period_label }}.`"
            />

            <div v-for="prod in products" :key="prod.product_code" class="space-y-3">
                <div>
                    <h2 class="text-lg font-medium text-on-surface">DAFTAR PINJAMAN VERIFIKASI {{ prod.product_name.toUpperCase() }}</h2>
                    <p class="text-xs text-on-surface-variant">Kode Produk: {{ prod.product_code }}</p>
                </div>

                <div v-for="village in prod.villages" :key="village.village_code" class="space-y-2">
                    <AppCard :padded="false">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant/20 px-3 py-2">
                            <p class="text-xs font-medium text-on-surface">{{ village.village_code }}. {{ village.village_name }}</p>
                        </div>
                        <SmartDataTable
                            :rows="loanRows(village)"
                            :columns="columns"
                            :pagination="paginationFor(loanRows(village).length)"
                            url="/lending/reports/verifikasi"
                            :per-page="15"
                            :per-page-options="[15]"
                            empty-title="Tidak ada data"
                        >
                            <template #cell-verified_at="{ row }">{{ formatDate(row.verified_at) }}</template>
                            <template #cell-tempo_label="{ row }">{{ row.tempo_label }}</template>
                            <template #cell-rekom_verifikator="{ row }">{{ row.rekom_verifikator }}</template>
                        </SmartDataTable>
                        <div class="flex items-center justify-between border-t border-outline-variant/20 px-3 py-2">
                            <p class="text-xs font-medium text-on-surface">Jumlah {{ village.village_name }}</p>
                            <p class="text-xs font-medium text-on-surface">{{ formatNumber(village.subtotal.verifikasi) }}</p>
                        </div>
                    </AppCard>
                </div>

                <AppCard bordered class="flex items-center justify-between">
                    <p class="text-sm font-medium uppercase tracking-wide text-on-surface">J U M L A H</p>
                    <p class="text-sm font-medium text-primary">{{ formatNumber(prod.totals.verifikasi) }}</p>
                </AppCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
