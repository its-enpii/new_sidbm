<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppEmptyState from '../../../Components/AppEmptyState.vue';
import SmartSelect from '../../../Components/SmartSelect.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';
import { useMoney } from '../../../composables/useMoney';

const { can } = useCan();
const { money } = useMoney();

const props = defineProps({
    year: { type: Number, required: true },
    month: { type: Number, required: true },
    weekly: { type: Boolean, default: false },
    period_label: { type: String, required: true },
    identity: { type: Object, required: true },
    products: { type: Array, required: true },
    totals: { type: Object, required: true },
    periode_mulai: { type: String, required: true },
    periode_akhir: { type: String, required: true },
    filters: { type: Object, required: true },
});

const selectedYear = ref(String(props.filters.year));
const selectedMonth = ref(String(props.filters.month));
const selectedWeekly = ref(props.filters.weekly ? '1' : '0');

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

const periodTypeOptions = [
    { value: '0', label: 'Bulanan' },
    { value: '1', label: 'Mingguan' },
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

function query() {
    return { year: selectedYear.value, month: selectedMonth.value, weekly: selectedWeekly.value };
}

function apply() {
    router.get('/lending/reports/kolek-kelompok', query(), { preserveState: true, replace: true });
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams(query());
    return `/lending/reports/kolek-kelompok/pdf?${q.toString()}`;
});

const riskOf = (totals) => (Number(totals.kolek2_diragukan) || 0) * 0.5 + (Number(totals.kolek3_macet) || 0);
</script>

<template>
    <Head title="Kolektibilitas Rekap Kelompok" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.18em] text-on-surface-variant">Laporan Piutang</p>
                    <h1 class="mt-1 text-2xl font-bold text-primary">Kolektibilitas Rekap Kelompok{{ weekly ? ' (Mingguan)' : '' }}</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Lancar (menunggak 1-3), Diragukan (4-5), Macet (6+) — {{ period_label }}
                    </p>
                </div>
                <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                    <AppButton variant="outline" icon="picture_as_pdf">Cetak PDF</AppButton>
                </a>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Jumlah Pinjaman</p>
                    <p class="mt-2 text-2xl font-bold text-primary">{{ totals.loans_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Total Saldo</p>
                    <p class="mt-2 text-2xl font-bold text-on-surface">{{ money(totals.saldo) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Resiko Pinjaman</p>
                    <p class="mt-2 text-2xl font-bold text-error">{{ money(riskOf(totals)) }}</p>
                </AppCard>
            </div>

            <AppCard padded>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <SmartSelect v-model="selectedYear" label="Tahun" :options="yearOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedMonth" label="Bulan" :options="monthOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedWeekly" label="Jenis Periode" :options="periodTypeOptions" @update:model-value="apply" />
                </div>
            </AppCard>

            <AppEmptyState
                v-if="!products.length"
                icon="check_circle"
                title="Tidak ada data"
                :description="`Tidak ditemukan data kolektibilitas pada periode ${period_label}.`"
            />

            <div v-for="prod in products" :key="prod.product_code" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-bold text-on-surface">DAFTAR KOLEKTIBILITAS REKAP KELOMPOK {{ prod.product_name.toUpperCase() }}{{ weekly ? ' MINGGUAN' : '' }}</h2>
                        <p class="text-xs text-on-surface-variant">Kode Produk: {{ prod.product_code }} · Periode {{ formatDate(periode_mulai) }} – {{ formatDate(periode_akhir) }}</p>
                    </div>
                    <AppBadge tone="error-soft">Resiko {{ money(riskOf(prod.totals)) }}</AppBadge>
                </div>

                <div v-for="village in prod.villages" :key="village.village_code" class="space-y-2">
                    <AppCard class="overflow-x-auto p-0">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant/20 px-3 py-2">
                            <p class="text-xs font-semibold text-on-surface">{{ village.village_code }}. {{ village.village_name }}</p>
                            <AppBadge tone="neutral">{{ village.loans.length }} Pinjaman</AppBadge>
                        </div>

                        <!-- component-first: tabel laporan multi-header colspan mengikuti format akuntansi legacy; SmartDataTable belum mendukung header bertingkat + blok resiko pinjaman. -->
                        <table class="w-full border-collapse text-left text-xs">
                            <thead class="bg-surface-container-low text-on-surface-variant">
                                <tr>
                                    <th class="p-3 font-semibold" rowspan="2">No</th>
                                    <th class="p-3 font-semibold" rowspan="2">Kelompok - Loan ID</th>
                                    <th class="p-3 text-center font-semibold" rowspan="2">Tanggal Cair</th>
                                    <th class="p-3 text-right font-semibold" rowspan="2">Alokasi</th>
                                    <th class="p-3 text-right font-semibold" rowspan="2">Saldo</th>
                                    <th class="p-3 text-center font-semibold" rowspan="2">%</th>
                                    <th class="p-3 text-center font-semibold" colspan="2">Tunggakan</th>
                                    <th class="p-3 text-center font-semibold" rowspan="2">Nb</th>
                                    <th class="p-3 text-right font-semibold">Lancar</th>
                                    <th class="p-3 text-right font-semibold">Diragukan</th>
                                    <th class="p-3 text-right font-semibold">Macet</th>
                                </tr>
                                <tr>
                                    <th class="p-3 text-right font-semibold">Pokok</th>
                                    <th class="p-3 text-right font-semibold">Jasa</th>
                                    <th class="p-3 text-right font-semibold">(Menunggak 1-3)</th>
                                    <th class="p-3 text-right font-semibold">(Menunggak 4-5)</th>
                                    <th class="p-3 text-right font-semibold">(Menunggak 6+)</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-outline-variant/20">
                                <tr v-for="(loan, idx) in village.loans" :key="loan.loan_id" class="hover:bg-surface-container-low">
                                    <td class="p-3 text-on-surface-variant">{{ idx + 1 }}</td>
                                    <td class="p-3">
                                        <p class="font-semibold text-on-surface">{{ loan.group_name }}</p>
                                        <p class="text-[11px] text-on-surface-variant">#{{ loan.loan_id }}</p>
                                    </td>
                                    <td class="p-3 text-center text-on-surface-variant">{{ formatDate(loan.disbursed_at) }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ money(loan.alokasi) }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ money(loan.saldo) }}</td>
                                    <td class="p-3 text-center text-on-surface-variant">{{ loan.percent }}</td>
                                    <td class="p-3 text-right text-error">{{ money(loan.tunggakan_pokok) }}</td>
                                    <td class="p-3 text-right text-error">{{ money(loan.tunggakan_jasa) }}</td>
                                    <td class="p-3 text-center text-on-surface-variant">{{ loan.months_late }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ money(loan.kolek1_lancar) }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ money(loan.kolek2_diragukan) }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ money(loan.kolek3_macet) }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-surface-container-low font-bold text-on-surface">
                                <tr class="border-t border-outline-variant/40">
                                    <td colspan="3" class="p-3">Jumlah {{ village.village_name }}</td>
                                    <td class="p-3 text-right">{{ money(village.subtotal.alokasi) }}</td>
                                    <td class="p-3 text-right">{{ money(village.subtotal.saldo) }}</td>
                                    <td class="p-3 text-center">{{ village.subtotal.alokasi > 0 ? Math.floor((village.subtotal.saldo / village.subtotal.alokasi) * 100) : 0 }}</td>
                                    <td class="p-3 text-right text-error">{{ money(village.subtotal.tunggakan_pokok) }}</td>
                                    <td class="p-3 text-right text-error">{{ money(village.subtotal.tunggakan_jasa) }}</td>
                                    <td class="p-3"/>
                                    <td class="p-3 text-right">{{ money(village.subtotal.kolek1_lancar) }}</td>
                                    <td class="p-3 text-right">{{ money(village.subtotal.kolek2_diragukan) }}</td>
                                    <td class="p-3 text-right">{{ money(village.subtotal.kolek3_macet) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </AppCard>
                </div>

                <AppCard class="bg-surface-container-low">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Jumlah {{ prod.product_code }}</p>
                        <div class="flex flex-wrap items-center gap-6">
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Alokasi</p>
                                <p class="text-sm font-bold text-on-surface">{{ money(prod.totals.alokasi) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Saldo</p>
                                <p class="text-sm font-bold text-on-surface">{{ money(prod.totals.saldo) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Lancar</p>
                                <p class="text-sm font-bold text-on-surface">{{ money(prod.totals.kolek1_lancar) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Diragukan</p>
                                <p class="text-sm font-bold text-warning">{{ money(prod.totals.kolek2_diragukan) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Macet</p>
                                <p class="text-sm font-bold text-error">{{ money(prod.totals.kolek3_macet) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Resiko Pinjaman</p>
                                <p class="text-sm font-bold text-error">{{ money(riskOf(prod.totals)) }}</p>
                            </div>
                        </div>
                    </div>
                </AppCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
