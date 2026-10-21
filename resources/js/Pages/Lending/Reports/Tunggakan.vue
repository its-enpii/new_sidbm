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

const productOptions = computed(() => [
    { value: 'all', label: 'Semua Produk' },
    ...props.products.map((p) => ({ value: p.product_code, label: `${p.product_name} (${p.product_code})` })),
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
        '/lending/reports/tunggakan',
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
    return `/lending/reports/tunggakan/pdf?${q.toString()}`;
});

function villageLoanCount(village) {
    return village.loans ? village.loans.length : 0;
}
</script>

<template>
    <Head title="Daftar Tunggakan Pinjaman" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.18em] text-on-surface-variant">Laporan Pinjaman</p>
                    <h1 class="mt-1 text-2xl font-bold text-primary">Daftar Tunggakan Pinjaman</h1>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        Pinjaman aktif dengan tunggakan pokok dan/atau jasa per produk &amp; desa — {{ period_label }}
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
                    <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Jumlah Pinjaman</p>
                    <p class="mt-2 text-2xl font-bold text-primary">{{ totals.loans_count }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Tunggakan Pokok</p>
                    <p class="mt-2 text-2xl font-bold text-error">{{ formatMoney(totals.tunggakan_pokok) }}</p>
                </AppCard>
                <AppCard bordered>
                    <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Tunggakan Jasa</p>
                    <p class="mt-2 text-2xl font-bold text-error">{{ formatMoney(totals.tunggakan_jasa) }}</p>
                </AppCard>
            </div>

            <AppCard padded>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <SmartSelect v-model="selectedYear" label="Tahun" :options="yearOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedMonth" label="Bulan" :options="monthOptions" @update:model-value="apply" />
                    <SmartSelect v-model="selectedProduct" label="Produk Pinjaman" :options="productOptions" @update:model-value="apply" />
                </div>
            </AppCard>

            <AppEmptyState
                v-if="!products.length"
                icon="check_circle"
                title="Tidak ada tunggakan"
                :description="`Tidak ditemukan pinjaman menunggak pada periode ${period_label}.`"
            />

            <div v-for="prod in products" :key="prod.product_code" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-bold text-on-surface">{{ prod.product_name }}</h2>
                        <p class="text-xs text-on-surface-variant">Kode Produk: {{ prod.product_code }} · Akad: {{ prod.method_label || '-' }}</p>
                    </div>
                    <AppBadge tone="error-soft">{{ formatMoney(prod.totals.tunggakan_pokok + prod.totals.tunggakan_jasa) }}</AppBadge>
                </div>

                <div v-for="village in prod.villages" :key="village.village_code" class="space-y-2">
                    <AppCard class="overflow-x-auto p-0">
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-outline-variant/20 px-3 py-2">
                            <p class="text-xs font-semibold text-on-surface">
                                {{ village.village_code }}. {{ village.village_name }}
                            </p>
                            <AppBadge tone="neutral">{{ villageLoanCount(village) }} Pinjaman</AppBadge>
                        </div>

                        <!-- component-first: tabel laporan multi-kolom mengikuti format akuntansi legacy; SmartDataTable belum mendukung subtotal per desa. -->
                        <table class="w-full border-collapse text-left text-xs">
                            <thead class="bg-surface-container-low text-on-surface-variant">
                                <tr>
                                    <th class="p-3 font-semibold">No</th>
                                    <th class="p-3 font-semibold">Kelompok - Loan ID.</th>
                                    <th class="p-3 font-semibold">Telpon</th>
                                    <th class="p-3 text-center font-semibold">Angg.</th>
                                    <th class="p-3 text-center font-semibold">Tgl Cair</th>
                                    <th class="p-3 text-center font-semibold">Tempo</th>
                                    <th class="p-3 text-right font-semibold">Alokasi</th>
                                    <th class="p-3 text-right font-semibold">Saldo</th>
                                    <th class="p-3 text-right font-semibold">Tunggakan Pokok</th>
                                    <th class="p-3 text-right font-semibold">Tunggakan Jasa</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-outline-variant/20">
                                <tr v-for="(loan, idx) in village.loans" :key="loan.loan_id" class="hover:bg-surface-container-low">
                                    <td class="p-3 text-on-surface-variant">{{ idx + 1 }}</td>
                                    <td class="p-3">
                                        <p class="font-semibold text-on-surface">{{ loan.group_name }}</p>
                                        <p class="text-[11px] text-on-surface-variant">{{ loan.ketua }} · #{{ loan.loan_id }}</p>
                                    </td>
                                    <td class="p-3 text-on-surface-variant">{{ loan.phone }}</td>
                                    <td class="p-3 text-center text-on-surface-variant">{{ loan.members_count }}</td>
                                    <td class="p-3 text-center text-on-surface-variant">{{ formatDate(loan.disbursed_at) }}</td>
                                    <td class="p-3 text-center text-on-surface-variant">{{ loan.tempo_label }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ formatMoney(loan.alokasi) }}</td>
                                    <td class="p-3 text-right text-on-surface-variant">{{ formatMoney(loan.saldo) }}</td>
                                    <td class="p-3 text-right font-semibold text-error">{{ formatMoney(loan.tunggakan_pokok) }}</td>
                                    <td class="p-3 text-right font-semibold text-error">{{ formatMoney(loan.tunggakan_jasa) }}</td>
                                </tr>
                            </tbody>
                            <tfoot class="bg-surface-container-low font-bold text-on-surface">
                                <tr class="border-t border-outline-variant/40">
                                    <td colspan="6" class="p-3">Jumlah {{ village.village_name }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(village.subtotal.alokasi) }}</td>
                                    <td class="p-3 text-right">{{ formatMoney(village.subtotal.saldo) }}</td>
                                    <td class="p-3 text-right text-error">{{ formatMoney(village.subtotal.tunggakan_pokok) }}</td>
                                    <td class="p-3 text-right text-error">{{ formatMoney(village.subtotal.tunggakan_jasa) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </AppCard>
                </div>

                <AppCard class="bg-surface-container-low">
                    <div class="flex flex-wrap items-center justify-between gap-4">
                        <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Total {{ prod.product_code }}</p>
                        <div class="flex flex-wrap items-center gap-6">
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Alokasi</p>
                                <p class="text-sm font-bold text-on-surface">{{ formatMoney(prod.totals.alokasi) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Saldo</p>
                                <p class="text-sm font-bold text-on-surface">{{ formatMoney(prod.totals.saldo) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Tunggakan Pokok</p>
                                <p class="text-sm font-bold text-error">{{ formatMoney(prod.totals.tunggakan_pokok) }}</p>
                            </div>
                            <div class="text-right">
                                <p class="text-[11px] text-on-surface-variant">Tunggakan Jasa</p>
                                <p class="text-sm font-bold text-error">{{ formatMoney(prod.totals.tunggakan_jasa) }}</p>
                            </div>
                        </div>
                    </div>
                </AppCard>
            </div>

            <AppCard v-if="products.length" class="bg-surface-container-low">
                <div class="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-on-surface-variant">Grand Total</p>
                        <p class="mt-1 text-sm text-on-surface">{{ totals.loans_count }} pinjaman menunggak</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-6">
                        <div class="text-right">
                            <p class="text-[11px] text-on-surface-variant">Tunggakan Pokok</p>
                            <p class="text-2xl font-bold text-error">{{ formatMoney(totals.tunggakan_pokok) }}</p>
                        </div>
                        <div class="text-right">
                            <p class="text-[11px] text-on-surface-variant">Tunggakan Jasa</p>
                            <p class="text-2xl font-bold text-error">{{ formatMoney(totals.tunggakan_jasa) }}</p>
                        </div>
                    </div>
                </div>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
