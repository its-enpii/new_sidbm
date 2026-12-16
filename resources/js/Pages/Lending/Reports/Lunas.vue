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
        '/lending/reports/lunas',
        { year: selectedYear.value, month: selectedMonth.value },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({ year: selectedYear.value, month: selectedMonth.value });
    return `/lending/reports/lunas/pdf?${q.toString()}`;
});

function memberRows(village) {
    const rows = [];
    (village.groups || []).forEach((g) => {
        (g.members || []).forEach((m) => {
            rows.push({ ...m, group_name: g.group_name, key: `${g.loan_id}-${m.member_name}` });
        });
    });
    return rows;
}

const columns = [
    { key: 'member_name', label: 'Nama Anggota', class: 'font-medium' },
    { key: 'address', label: 'Alamat' },
    { key: 'pengajuan', label: 'Pengajuan', class: 'text-right' },
    { key: 'pinjaman_lalu', label: 'Pinjaman Lalu', class: 'text-right' },
    { key: 'verifikasi', label: 'Verifikasi', class: 'text-right' },
    { key: 'verifikasi_lalu', label: 'Verifikasi Lalu', class: 'text-right' },
    { key: 'alokasi', label: 'Alokasi', class: 'text-right' },
    { key: 'alokasi_lalu', label: 'Alokasi Lalu', class: 'text-right' },
];

const paginationFor = (count) => ({ current_page: 1, last_page: 1, from: 1, to: count, total: count });
</script>

<template>
    <Head title="Rekap Lunas" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Laporan Piutang</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Rekap Lunas</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">Daftar pinjaman kelompok yang lunas pada tahun berjalan — {{ period_label }}</p>
                </div>
                <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                    <AppButton variant="outline" icon="picture_as_pdf">Cetak PDF</AppButton>
                </a>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Pinjaman Lunas</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.loans_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Anggota</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.members_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Total Alokasi</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ money(totals.alokasi) }}</p>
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
                            :rows="memberRows(village)"
                            :columns="columns"
                            :pagination="paginationFor(memberRows(village).length)"
                            url="/lending/reports/lunas"
                            :per-page="15"
                            :per-page-options="[15]"
                            empty-title="Tidak ada data"
                        >
                            <template #cell-pengajuan="{ row }">{{ money(row.pengajuan) }}</template>
                            <template #cell-pinjaman_lalu="{ row }">{{ money(row.pinjaman_lalu) }}</template>
                            <template #cell-verifikasi="{ row }">{{ money(row.verifikasi) }}</template>
                            <template #cell-verifikasi_lalu="{ row }">{{ money(row.verifikasi_lalu) }}</template>
                            <template #cell-alokasi="{ row }">{{ money(row.alokasi) }}</template>
                            <template #cell-alokasi_lalu="{ row }">{{ money(row.alokasi_lalu) }}</template>
                        </SmartDataTable>
                    </AppCard>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
