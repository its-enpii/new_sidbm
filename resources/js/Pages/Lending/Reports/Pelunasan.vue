<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppEmptyState from '../../../Components/AppEmptyState.vue';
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

function apply() {
    router.get(
        '/lending/reports/pelunasan',
        { year: selectedYear.value, month: selectedMonth.value },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({ year: selectedYear.value, month: selectedMonth.value });
    return `/lending/reports/pelunasan/pdf?${q.toString()}`;
});

const columns = [
    { key: 'group_name', label: 'Nama Kelompok', class: 'font-medium' },
    { key: 'ketua', label: 'Ketua' },
    { key: 'address', label: 'Alamat' },
    { key: 'phone', label: 'Telpon', class: 'text-center' },
    { key: 'disbursed_at', label: 'Tgl Cair', class: 'text-center' },
    { key: 'sisa_waktu', label: 'Sisa Waktu', class: 'text-center' },
    { key: 'sisa_pokok', label: 'Pokok', class: 'text-right' },
    { key: 'sisa_jasa', label: 'Jasa', class: 'text-right' },
    { key: 'sisa_jumlah', label: 'Jumlah', class: 'text-right' },
];

function loanRows(village) {
    return (village.loans || []).map((l) => ({ ...l, group_name: `${l.group_name} - ${l.loan_id}`, key: l.loan_id }));
}

const paginationFor = (count) => ({ current_page: 1, last_page: 1, from: 1, to: count, total: count });
</script>

<template>
    <Head title="Daftar Kelompok Pelunasan 3 Bulan Kedepan" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Laporan Piutang</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Daftar Kelompok Pelunasan 3 Bulan Kedepan</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">Kelompok dengan sisa waktu pelunasan 0 s.d. 3 bulan — {{ period_label }}</p>
                </div>
                <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                    <AppButton variant="outline" icon="picture_as_pdf">Cetak PDF</AppButton>
                </a>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Kelompok</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.loans_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Sisa Pokok</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ money(totals.sisa_pokok) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Sisa Jumlah</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ money(totals.sisa_jumlah) }}</p>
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
                icon="check_circle"
                title="Tidak ada data"
                :description="`Tidak ditemukan data pada periode {{ period_label }}.`"
            />

            <div v-for="prod in products" :key="prod.product_code" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-medium text-on-surface">{{ prod.product_name }}</h2>
                        <p class="text-xs text-on-surface-variant">Kode Produk: {{ prod.product_code }}</p>
                    </div>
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
                            url="/lending/reports/pelunasan"
                            :per-page="15"
                            :per-page-options="[15]"
                            empty-title="Tidak ada data"
                        >
                            <template #cell-disbursed_at="{ row }">{{ formatDate(row.disbursed_at) }}</template>
                            <template #cell-sisa_pokok="{ row }">{{ money(row.sisa_pokok) }}</template>
                            <template #cell-sisa_jasa="{ row }">{{ money(row.sisa_jasa) }}</template>
                            <template #cell-sisa_jumlah="{ row }">{{ money(row.sisa_jumlah) }}</template>
                        </SmartDataTable>
                    </AppCard>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
