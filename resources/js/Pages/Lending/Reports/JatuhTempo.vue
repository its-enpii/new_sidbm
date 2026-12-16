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

const { can } = useCan();

const props = defineProps({
    year: { type: Number, required: true },
    month: { type: Number, required: true },
    day: { type: Number, default: null },
    due_date: { type: String, required: true },
    period_label: { type: String, required: true },
    identity: { type: Object, required: true },
    loans: { type: Array, required: true },
    totals: { type: Object, required: true },
    villages: { type: Array, required: true },
    filters: { type: Object, required: true },
});

const selectedYear = ref(String(props.filters.year));
const selectedMonth = ref(String(props.filters.month));
const selectedDay = ref(props.filters.day ? String(props.filters.day) : '');
const selectedVillage = ref(props.filters.village_row_id ? String(props.filters.village_row_id) : '');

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

const dayOptions = computed(() => {
    const year = Number(selectedYear.value);
    const month = Number(selectedMonth.value);
    const lastDay = new Date(year, month, 0).getDate();
    const list = [{ value: '', label: 'Semua Tanggal (Bulan Penuh)' }];
    for (let d = 1; d <= lastDay; d++) {
        list.push({ value: String(d), label: `Tanggal ${d}` });
    }
    return list;
});

const villageOptions = computed(() => [
    { value: '', label: 'Semua Desa' },
    ...props.villages,
]);

const money = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
function formatMoney(v) {
    return money.format(Number(v || 0));
}

function formatDate(value) {
    if (!value) return '-';
    const parts = String(value).slice(0, 10).split('-');
    if (parts.length !== 3) return value;
    return `${parts[2]}/${parts[1]}/${parts[0].slice(2)}`;
}

function apply() {
    router.get(
        '/lending/reports/jatuh-tempo',
        {
            year: selectedYear.value,
            month: selectedMonth.value,
            day: selectedDay.value || undefined,
            village_row_id: selectedVillage.value || undefined,
        },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({ year: selectedYear.value, month: selectedMonth.value });
    if (selectedDay.value) q.set('day', selectedDay.value);
    if (selectedVillage.value) q.set('village_row_id', selectedVillage.value);
    return `/lending/reports/jatuh-tempo/pdf?${q.toString()}`;
});
</script>

<template>
    <Head title="Tagihan Jatuh Tempo" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Laporan Pinjaman</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Daftar Tagihan Jatuh Tempo</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Tagihan angsuran yang jatuh tempo pada periode berjalan — {{ period_label }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                        <AppButton variant="outline" icon="picture_as_pdf">Cetak PDF</AppButton>
                    </a>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Pinjaman</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.loans_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Jumlah Angsuran</p>
                    <p class="mt-2 text-2xl font-medium text-primary">{{ totals.installments_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Total Tagihan</p>
                    <p class="mt-2 text-2xl font-medium text-error">{{ formatMoney(totals.tunggakan_pokok + totals.tunggakan_jasa) }}</p>
                </AppCard>
            </div>

            <AppCard padded>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <SmartSelect v-model="selectedYear" label="Tahun" :options="yearOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedMonth" label="Bulan" :options="monthOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedDay" label="Hari / Tanggal" :options="dayOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedVillage" label="Desa" :options="villageOptions" option-variant="two-line" @update:model-value="apply" />
                </div>
            </AppCard>

            <AppEmptyState
                v-if="!loans.length"
                icon="event_available"
                title="Tidak ada tagihan jatuh tempo"
                :description="`Tidak ditemukan tagihan jatuh tempo pada periode ${period_label}.`"
            />

            <AppCard v-else :padded="false" class="overflow-x-auto">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant/20 px-3 py-2">
                    <p class="text-sm font-medium text-on-surface">DAFTAR TAGIHAN HARI INI</p>
                    <AppBadge tone="primary-soft">{{ loans.length }} Pinjaman</AppBadge>
                </div>

                <!-- component-first: tabel laporan mengikuti format akuntansi legacy; kolom ringkas & subtotal belum cocok untuk SmartDataTable. -->
                <table class="w-full border-collapse text-left text-xs">
                    <thead class="bg-surface-container-low text-on-surface-variant">
                        <tr>
                            <th class="p-3 font-medium">No</th>
                            <th class="p-3 font-medium">Kelompok - Loan ID.</th>
                            <th class="p-3 font-medium">Ketua</th>
                            <th class="p-3 font-medium">Alamat</th>
                            <th class="p-3 text-center font-medium">Tgl Cair</th>
                            <th class="p-3 text-right font-medium">Alokasi</th>
                            <th class="p-3 text-right font-medium">Tunggakan Pokok</th>
                            <th class="p-3 text-right font-medium">Tunggakan Jasa</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20">
                        <tr v-for="(loan, idx) in loans" :key="loan.loan_id" class="hover:bg-surface-container-low">
                            <td class="p-3 text-on-surface-variant">{{ idx + 1 }}</td>
                            <td class="p-3">
                                <p class="font-medium text-on-surface">{{ loan.group_name }}</p>
                                <p class="text-[11px] text-on-surface-variant">#{{ loan.loan_id }}</p>
                            </td>
                            <td class="p-3 text-on-surface-variant">{{ loan.ketua || '-' }}</td>
                            <td class="p-3 text-on-surface-variant">{{ loan.alamat || loan.village_name }}</td>
                            <td class="p-3 text-center text-on-surface-variant">{{ formatDate(loan.disbursed_at) }}</td>
                            <td class="p-3 text-right text-on-surface-variant">{{ formatMoney(loan.alokasi) }}</td>
                            <td class="p-3 text-right font-medium text-error">{{ formatMoney(loan.tunggakan_pokok) }}</td>
                            <td class="p-3 text-right font-medium text-error">{{ formatMoney(loan.tunggakan_jasa) }}</td>
                        </tr>
                    </tbody>
                    <tfoot class="bg-surface-container-low font-medium text-on-surface">
                        <tr class="border-t border-outline-variant/40">
                            <td colspan="5" class="p-3">J U M L A H</td>
                            <td class="p-3 text-right">{{ formatMoney(totals.alokasi) }}</td>
                            <td class="p-3 text-right text-error">{{ formatMoney(totals.tunggakan_pokok) }}</td>
                            <td class="p-3 text-right text-error">{{ formatMoney(totals.tunggakan_jasa) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
