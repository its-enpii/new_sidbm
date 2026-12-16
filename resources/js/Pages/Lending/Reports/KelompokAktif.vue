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
        '/lending/reports/kelompok-aktif',
        { year: selectedYear.value, month: selectedMonth.value },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({ year: selectedYear.value, month: selectedMonth.value });
    return `/lending/reports/kelompok-aktif/pdf?${q.toString()}`;
});

const columns = [
    { key: 'group_name', label: 'Kelompok - Loan ID.', class: 'font-medium' },
    { key: 'members_count', label: 'Angg.', class: 'text-center' },
    { key: 'disbursed_at', label: 'Tgl Cair', class: 'text-center' },
    { key: 'tempo_label', label: 'Tempo', class: 'text-center' },
    { key: 'alokasi', label: 'Alokasi', class: 'text-right' },
    { key: 'saldo', label: 'Saldo', class: 'text-right' },
    { key: 'tunggakan_pokok', label: 'Tunggakan Pokok', class: 'text-right' },
    { key: 'tunggakan_jasa', label: 'Tunggakan Jasa', class: 'text-right' },
    { key: 'status', label: 'Status', class: 'text-center' },
];

function rowsFor(village) {
    return (village.loans || []).map((loan) => ({
        ...loan,
        group_name: `${loan.group_name} - ${loan.loan_id}`,
        alokasi_fmt: money(loan.alokasi),
    }));
}

const statusTone = { L: 'success', H: 'error', A: 'primary' };
</script>

<template>
    <Head title="Daftar Kelompok Aktif" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Laporan Piutang</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Daftar Kelompok Aktif</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Rekap kelompok aktif per jenis produk — {{ period_label }}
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
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Total Alokasi</p>
                    <p class="mt-2 text-2xl font-medium text-on-surface">{{ money(totals.alokasi) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Total Saldo</p>
                    <p class="mt-2 text-2xl font-medium text-on-surface">{{ money(totals.saldo) }}</p>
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
                title="Tidak ada kelompok aktif"
                :description="`Tidak ditemukan kelompok aktif pada periode ${period_label}.`"
            />

            <div v-for="prod in products" :key="prod.product_code" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-medium text-on-surface">{{ prod.product_name }}</h2>
                        <p class="text-xs text-on-surface-variant">Kode Produk: {{ prod.product_code }}</p>
                    </div>
                    <AppBadge tone="primary">{{ prod.totals.loans_count }} pinjaman</AppBadge>
                </div>

                <div v-for="village in prod.villages" :key="village.village_code" class="space-y-2">
                    <AppCard :padded="false">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant/20 px-3 py-2">
                            <p class="text-xs font-medium text-on-surface">{{ village.village_code }}. {{ village.village_name }}</p>
                            <AppBadge tone="neutral">{{ village.loans.length }} pinjaman</AppBadge>
                        </div>
                        <SmartDataTable
                            :rows="rowsFor(village)"
                            :columns="columns"
                            :pagination="{ current_page: 1, last_page: 1, from: 1, to: village.loans.length, total: village.loans.length }"
                            url="/lending/reports/kelompok-aktif"
                            :per-page="village.loans.length || 15"
                            :per-page-options="[village.loans.length || 15]"
                            empty-title="Tidak ada data"
                        >
                            <template #cell-disbursed_at="{ row }">{{ formatDate(row.disbursed_at) }}</template>
                            <template #cell-alokasi="{ row }">{{ money(row.alokasi) }}</template>
                            <template #cell-saldo="{ row }">{{ money(row.saldo) }}</template>
                            <template #cell-tunggakan_pokok="{ row }">{{ money(row.tunggakan_pokok) }}</template>
                            <template #cell-tunggakan_jasa="{ row }">{{ money(row.tunggakan_jasa) }}</template>
                            <template #cell-status="{ row }">
                                <AppBadge :tone="statusTone[row.status] || 'neutral'">{{ row.status_label }}</AppBadge>
                            </template>
                        </SmartDataTable>
                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-outline-variant/40 bg-surface-container-low px-3 py-2 text-xs font-medium text-on-surface">
                            <span>Jumlah {{ village.village_name }}</span>
                            <span class="flex gap-4">
                                <span>Alokasi {{ money(village.subtotal.alokasi) }}</span>
                                <span>Saldo {{ money(village.subtotal.saldo) }}</span>
                                <span>Tunggakan Pokok {{ money(village.subtotal.tunggakan_pokok) }}</span>
                                <span>Tunggakan Jasa {{ money(village.subtotal.tunggakan_jasa) }}</span>
                            </span>
                        </div>
                    </AppCard>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
