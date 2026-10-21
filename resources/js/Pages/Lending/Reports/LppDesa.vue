<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import SmartSelect from '../../../Components/SmartSelect.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';

const { can } = useCan();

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
const selectedProduct = ref(props.filters.product || 'all');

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

const money = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
function formatMoney(v) {
    return money.format(Number(v || 0));
}

// Capaian % = realisasi kumulatif pokok / target pokok (selaras kolom % legacy).
function capaian(row) {
    const target = Number(row?.target_pokok || 0);
    if (target === 0) return '100';
    return String(Math.floor((Number(row?.real_kumulatif_pokok || 0) / target) * 100));
}

const loanPeriodEnd = computed(() => {
    const year = Number(selectedYear.value);
    const month = Number(selectedMonth.value);
    const lastDay = new Date(year, month, 0).getDate();
    return `${year}-${String(month).padStart(2, '0')}-${String(lastDay).padStart(2, '0')}`;
});

function apply() {
    router.get(
        '/lending/reports/lpp-desa',
        {
            year: selectedYear.value,
            month: selectedMonth.value,
            product: selectedProduct.value,
        },
        { preserveState: true, replace: true },
    );
}

const pdfUrl = computed(() => {
    const q = new URLSearchParams({
        year: selectedYear.value,
        month: selectedMonth.value,
        product: selectedProduct.value,
    });
    return `/lending/reports/lpp-desa/pdf?${q.toString()}`;
});
</script>

<template>
    <Head title="LPP Rekap Desa" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.18em] text-on-surface-variant">Laporan Piutang</p>
                    <h1 class="mt-1 text-2xl font-bold text-primary">LPP Rekap per Desa</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Daftar perkembangan piutang rekapitulasi desa (Target, Realisasi, Saldo, dan Tunggakan)
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <a v-if="can('loans.view')" :href="pdfUrl" target="_blank" class="inline-flex">
                        <AppButton variant="outline">
                            <span class="material-symbols-outlined mr-1.5 text-base">picture_as_pdf</span>
                            Cetak PDF
                        </AppButton>
                    </a>
                </div>
            </div>

            <!-- Filters -->
            <AppCard class="p-4">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-on-surface-variant mb-1">Tahun</label>
                        <SmartSelect v-model="selectedYear" :options="yearOptions" @update:model-value="apply" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-on-surface-variant mb-1">Bulan</label>
                        <SmartSelect v-model="selectedMonth" :options="monthOptions" @update:model-value="apply" />
                    </div>
                </div>
            </AppCard>

            <!-- Table per Product -->
            <div v-for="prod in products" :key="prod.product_code" class="space-y-3">
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-bold text-on-surface">
                        {{ prod.product_name }} ({{ prod.product_code }})
                    </h2>
                    <AppBadge tone="primary-soft">
                        {{ prod.villages.length }} Desa Terdata
                    </AppBadge>
                </div>

                <AppCard class="overflow-x-auto p-0">
                    <!-- component-first: tabel laporan multi-header colspan — belum bisa dimigrasikan ke SmartDataTable tanpa mengubah tampilan. Laporan ini WAJIB sesuai format akuntansi. -->
                    <table class="w-full text-left text-xs border-collapse">
                        <thead class="bg-surface-variant/40 text-on-surface font-semibold">
                            <tr class="border-b border-outline-variant/30 text-center">
                                <th rowspan="2" class="p-3 text-left">Kelompok - Loan ID</th>
                                <th rowspan="2" class="p-3">Kel</th>
                                <th rowspan="2" class="p-3 text-right">Alokasi</th>
                                <th colspan="2" class="p-3 border-l border-outline-variant/20">Target</th>
                                <th colspan="2" class="p-3 border-l border-outline-variant/20">Real s.d. Lalu</th>
                                <th colspan="2" class="p-3 border-l border-outline-variant/20">Real Bulan Ini</th>
                                <th colspan="2" class="p-3 border-l border-outline-variant/20">Real Kumulatif</th>
                                <th colspan="2" class="p-3 border-l border-outline-variant/20">Saldo</th>
                                <th rowspan="2" class="p-3 border-l border-outline-variant/20">%</th>
                                <th colspan="2" class="p-3 border-l border-outline-variant/20">Tunggakan</th>
                            </tr>
                            <tr class="border-b border-outline-variant/30 text-center text-[11px] text-on-surface-variant">
                                <th class="p-2 border-l border-outline-variant/20 text-right">Pokok</th>
                                <th class="p-2 text-right">Jasa</th>
                                <th class="p-2 border-l border-outline-variant/20 text-right">Pokok</th>
                                <th class="p-2 text-right">Jasa</th>
                                <th class="p-2 border-l border-outline-variant/20 text-right">Pokok</th>
                                <th class="p-2 text-right">Jasa</th>
                                <th class="p-2 border-l border-outline-variant/20 text-right">Pokok</th>
                                <th class="p-2 text-right">Jasa</th>
                                <th class="p-2 border-l border-outline-variant/20 text-right">Pokok</th>
                                <th class="p-2 text-right">Jasa</th>
                                <th class="p-2 border-l border-outline-variant/20 text-right">Pokok</th>
                                <th class="p-2 text-right">Jasa</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-outline-variant/20">
                            <template v-for="v in prod.villages" :key="v.village_name">
                                <tr class="bg-surface-variant/30 font-semibold text-on-surface">
                                    <td colspan="16" class="p-3">{{ v.village_name }}</td>
                                </tr>
                                <tr v-for="loan in (v.loans || [])" :key="loan.loan_id" class="hover:bg-surface-variant/20">
                                    <td class="p-3 font-medium text-on-surface">{{ loan.group_name }} - {{ loan.loan_number }}</td>
                                    <td class="p-3 text-center">1</td>
                                    <td class="p-3 text-right">{{ formatMoney(loan.alokasi) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(loan.target_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(loan.target_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(loan.real_lalu_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(loan.real_lalu_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(loan.real_ini_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(loan.real_ini_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20 font-semibold">{{ formatMoney(loan.real_kumulatif_pokok) }}</td>
                                    <td class="p-3 text-right font-semibold">{{ formatMoney(loan.real_kumulatif_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20 font-semibold text-primary">{{ formatMoney(loan.saldo_pokok) }}</td>
                                    <td class="p-3 text-right font-semibold text-primary">{{ formatMoney(loan.saldo_jasa) }}</td>
                                    <td class="p-3 text-center">{{ capaian(loan) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20 font-semibold" :class="loan.tunggakan_pokok > 0 ? 'text-error' : ''">
                                        {{ formatMoney(loan.tunggakan_pokok) }}
                                    </td>
                                    <td class="p-3 text-right font-semibold" :class="loan.tunggakan_jasa > 0 ? 'text-error' : ''">
                                        {{ formatMoney(loan.tunggakan_jasa) }}
                                    </td>
                                </tr>
                                <tr class="font-semibold text-on-surface">
                                    <td class="p-3">Aktif s.d. {{ loanPeriodEnd }}</td>
                                    <td class="p-3 text-center">{{ v.kelompok_count }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(v.alokasi) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(v.target_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(v.target_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(v.real_lalu_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(v.real_lalu_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(v.real_ini_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(v.real_ini_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(v.real_kumulatif_pokok) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(v.real_kumulatif_jasa) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20 text-primary">{{ formatMoney(v.saldo_pokok) }}</td>
                                    <td class="p-3 text-right text-primary">{{ formatMoney(v.saldo_jasa) }}</td>
                                    <td class="p-3 text-center">{{ capaian(v) }}</td>
                                    <td class="p-3 text-right border-l border-outline-variant/20" :class="v.tunggakan_pokok > 0 ? 'text-error' : ''">
                                        {{ formatMoney(v.tunggakan_pokok) }}
                                    </td>
                                    <td class="p-3 text-right" :class="v.tunggakan_jasa > 0 ? 'text-error' : ''">
                                        {{ formatMoney(v.tunggakan_jasa) }}
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot class="bg-surface-variant/40 font-bold text-on-surface">
                            <tr class="border-t border-outline-variant/40">
                                <td class="p-3" colspan="2">TOTAL {{ prod.product_code }}</td>
                                <td class="p-3 text-right">{{ formatMoney(prod.totals.alokasi) }}</td>
                                <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(prod.totals.target_pokok) }}</td>
                                <td class="p-3 text-right">{{ formatMoney(prod.totals.target_jasa) }}</td>
                                <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(prod.totals.real_lalu_pokok) }}</td>
                                <td class="p-3 text-right">{{ formatMoney(prod.totals.real_lalu_jasa) }}</td>
                                <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(prod.totals.real_ini_pokok) }}</td>
                                <td class="p-3 text-right">{{ formatMoney(prod.totals.real_ini_jasa) }}</td>
                                <td class="p-3 text-right border-l border-outline-variant/20">{{ formatMoney(prod.totals.real_kumulatif_pokok) }}</td>
                                <td class="p-3 text-right">{{ formatMoney(prod.totals.real_kumulatif_jasa) }}</td>
                                <td class="p-3 text-right border-l border-outline-variant/20 text-primary">{{ formatMoney(prod.totals.saldo_pokok) }}</td>
                                <td class="p-3 text-right text-primary">{{ formatMoney(prod.totals.saldo_jasa) }}</td>
                                <td class="p-3 text-center">{{ capaian(prod.totals) }}</td>
                                <td class="p-3 text-right border-l border-outline-variant/20" :class="prod.totals.tunggakan_pokok > 0 ? 'text-error' : ''">
                                    {{ formatMoney(prod.totals.tunggakan_pokok) }}
                                </td>
                                <td class="p-3 text-right" :class="prod.totals.tunggakan_jasa > 0 ? 'text-error' : ''">
                                    {{ formatMoney(prod.totals.tunggakan_jasa) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </AppCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>