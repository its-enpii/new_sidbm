<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppCard from '../../../Components/AppCard.vue';
import ReportPeriodFilter from '../../../Components/ReportPeriodFilter.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    period: { type: Object, required: true },
    identity: { type: Object, required: true },
    sub_judul: { type: String, required: true },
    sections: { type: Array, required: true },
    total_asset: { type: Number, required: true },
    total_liability_equity: { type: Number, required: true },
    difference: { type: Number, required: true },
    monthLabels: { type: Object, required: true },
    filters: { type: Object, required: true },
});

const page = ref(1);
const pageSize = 100;

const money = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
function formatMoney(v) {
    return money.format(Number(v || 0));
}

const columns = [
    { key: 'kode', label: 'Kode Akun', class: 'w-40 font-medium' },
    { key: 'nama', label: 'Nama Akun' },
    { key: 'saldo', label: 'Saldo', class: 'text-right' },
];

const rows = computed(() => {
    const out = [];
    for (const lev1 of props.sections) {
        out.push({
            key: `l1-${lev1.code}`,
            level: 1,
            kode: `${lev1.code}.`,
            nama: lev1.name,
            saldo: lev1.balance,
        });
        for (const lev2 of lev1.children || []) {
            out.push({
                key: `l2-${lev2.code}`,
                level: 2,
                kode: `${lev2.code}.`,
                nama: lev2.name,
                saldo: null,
            });
            for (const lev3 of lev2.children || []) {
                out.push({
                    key: `l3-${lev3.code}`,
                    level: 3,
                    kode: `${lev3.code}.`,
                    nama: lev3.name,
                    saldo: lev3.balance,
                });
                for (const lev4 of lev3.children || []) {
                    out.push({
                        key: `l4-${lev4.code}`,
                        level: 4,
                        kode: `${lev4.code}.`,
                        nama: lev4.name,
                        saldo: lev4.balance,
                    });
                }
            }
        }
    }
    return out;
});

const pagedRows = computed(() => {
    const start = (page.value - 1) * pageSize;
    return rows.value.slice(start, start + pageSize);
});

const pagination = computed(() => ({
    current_page: page.value,
    last_page: Math.max(1, Math.ceil(rows.value.length / pageSize)),
    from: rows.value.length ? (page.value - 1) * pageSize + 1 : 0,
    to: Math.min(page.value * pageSize, rows.value.length),
    total: rows.value.length,
}));
</script>

<template>
    <Head title="Catatan Atas Laporan Keuangan V2" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div>
                <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Pelaporan</p>
                <h1 class="mt-1 text-2xl font-medium text-primary">Catatan Atas Laporan Keuangan V2</h1>
                <p class="text-sm text-on-surface-variant">
                    {{ period.period_label }} · daftar akun bertingkat s.d. tanggal kondisi
                </p>
            </div>

            <AppCard density="dense">
                <ReportPeriodFilter
                    :year="filters.year"
                    :month="filters.month"
                    base-url="/accounting/reports/calk-v2"
                    pdf-url="/accounting/reports/calk-v2/pdf"
                />
            </AppCard>

            <AppCard density="dense">
                <p class="text-sm font-medium uppercase tracking-wide text-on-surface-variant">Catatan Atas Laporan Keuangan</p>
                <p class="mt-2 text-lg font-medium uppercase text-primary">{{ identity.legal_name }}</p>
                <p class="text-base font-medium uppercase text-on-surface">{{ sub_judul }}</p>
            </AppCard>

            <AppCard :padded="false">
                <SmartDataTable
                    :rows="pagedRows"
                    :columns="columns"
                    :pagination="pagination"
                    url="/accounting/reports/calk-v2"
                    :per-page="pageSize"
                    :per-page-options="[100]"
                    empty-title="Tidak ada data akun"
                >
                    <template #cell-kode="{ row }">
                        <span :class="row.level <= 2 ? 'font-medium' : ''">{{ row.kode }}</span>
                    </template>
                    <template #cell-nama="{ row }">
                        <span :class="row.level <= 2 ? 'font-medium text-on-surface' : ''">{{ row.nama }}</span>
                    </template>
                    <template #cell-saldo="{ row }">
                        <span v-if="row.saldo !== null" class="font-mono">{{ formatMoney(row.saldo) }}</span>
                    </template>
                </SmartDataTable>
            </AppCard>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Aset</p>
                    <p class="mt-2 text-xl font-medium text-primary">{{ formatMoney(total_asset) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Liabilitas + Ekuitas</p>
                    <p class="mt-2 text-xl font-medium text-primary">{{ formatMoney(total_liability_equity) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Selisih</p>
                    <p class="mt-2 text-xl font-medium" :class="difference === 0 ? 'text-primary' : 'text-error'">
                        {{ formatMoney(difference) }}
                    </p>
                </AppCard>
            </div>

            <AppCard v-if="difference !== 0" density="dense" class="border border-error/40">
                <p class="text-sm text-error">
                    Ada selisih antara Jumlah Aset dan Jumlah Liabilitas + Ekuitas sebesar
                    Rp. {{ formatMoney(total_asset - total_liability_equity) }}
                </p>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
