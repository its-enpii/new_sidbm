<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppCheckbox from '../../../Components/AppCheckbox.vue';
import AppDatePicker from '../../../Components/AppDatePicker.vue';
import AppHeaderActions from '../../../Components/AppHeaderActions.vue';
import AppInput from '../../../Components/AppInput.vue';
import AppModal from '../../../Components/AppModal.vue';
import AppTextarea from '../../../Components/AppTextarea.vue';
import SmartSelect from '../../../Components/SmartSelect.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';

const { can } = useCan();

const props = defineProps({
    rows: { type: Array, required: true },
    pagination: { type: Object, required: true },
    filters: { type: Object, required: true },
    sourceOptions: { type: Array, required: true },
    can_reverse: { type: Boolean, default: false },
});

const allowReverse = computed(() => props.can_reverse && can('journals.create'));

const headerActions = computed(() => [
    ...(can('installments.record') ? [{
        key: 'installment',
        label: 'Jurnal Angsuran',
        icon: 'payments',
        variant: 'primary',
        href: '/accounting/journal-entries/installment',
    }] : []),
    ...(can('journals.create') ? [{
        key: 'general-journal',
        label: 'Jurnal Umum',
        icon: 'add',
        variant: 'secondary',
        href: '/accounting/journal-entries/create',
    }] : []),
    {
        key: 'pdf',
        label: 'Rekap PDF',
        icon: 'picture_as_pdf',
        variant: 'secondary',
        href: '/accounting/reports/journals/pdf',
        target: '_blank',
    },
]);

const from = ref(props.filters.from);
const to = ref(props.filters.to);
const q = ref(props.filters.q || '');
const source = ref(props.filters.source || 'all');
const syncing = ref(false);

const columns = computed(() => [
    { key: 'selected', label: 'Pilih', class: 'text-center' },
    { key: 'journal_number', label: 'No / ID' },
    { key: 'transaction_date', label: 'Tanggal' },
    { key: 'source_type', label: 'Sumber' },
    { key: 'description', label: 'Uraian' },
    { key: 'amount', label: 'Nominal', class: 'text-right' },
    { key: 'status', label: 'Status', class: 'text-center' },
]);

// Multi-select state
const selectedRowIds = ref([]);

const reversableRowsOnPage = computed(() => props.rows.filter((r) => r.can_reverse));

const allSelected = computed(() =>
    props.rows.length > 0 &&
    props.rows.every((r) => selectedRowIds.value.includes(r.row_id)),
);

const isIndeterminate = computed(() =>
    selectedRowIds.value.length > 0 &&
    !allSelected.value &&
    props.rows.some((r) => selectedRowIds.value.includes(r.row_id)),
);

function toggleSelectAll(checked) {
    if (checked) {
        const idsToAdd = props.rows.map((r) => r.row_id);
        selectedRowIds.value = Array.from(new Set([...selectedRowIds.value, ...idsToAdd]));
    } else {
        const pageIds = new Set(props.rows.map((r) => r.row_id));
        selectedRowIds.value = selectedRowIds.value.filter((id) => !pageIds.has(id));
    }
}

const selectedReversableRowIds = computed(() =>
    reversableRowsOnPage.value
        .filter((r) => selectedRowIds.value.includes(r.row_id))
        .map((r) => r.row_id),
);

const selectedTotalAmount = computed(() =>
    props.rows
        .filter((r) => selectedRowIds.value.includes(r.row_id))
        .reduce((sum, r) => sum + Number(r.amount || 0), 0),
);

const selectedReversableTotalAmount = computed(() =>
    reversableRowsOnPage.value
        .filter((r) => selectedRowIds.value.includes(r.row_id))
        .reduce((sum, r) => sum + Number(r.amount || 0), 0),
);

watch(
    () => props.filters,
    (f) => {
        syncing.value = true;
        from.value = f.from;
        to.value = f.to;
        q.value = f.q || '';
        source.value = f.source || 'all';
        queueMicrotask(() => {
            syncing.value = false;
        });
    },
    { deep: true },
);

const money = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });
function formatMoney(v) {
    return money.format(Number(v || 0));
}
function formatDate(v) {
    if (!v) return '—';
    const d = new Date(v);
    if (Number.isNaN(d.getTime())) return v;
    return new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short', year: 'numeric' }).format(d);
}

const documentMenuOpen = ref(false);
const documentMenuTarget = ref(null);

function isInstallmentJournal(row) {
    return row.source_type === 'loan_installment'
        || (row.source_type === 'legacy_transaksi' && /\bAngs\.?\b/iu.test(row.description || ''));
}

function journalDocuments(row) {
    const entryId = row.row_id;
    const documents = [];

    if (isInstallmentJournal(row)) {
        documents.push(
            { label: 'Kuitansi', icon: 'receipt', url: `/accounting/journal-entries/${entryId}/installment-receipt` },
            { label: 'Kuitansi Dot Matrix', icon: 'print', url: `/accounting/journal-entries/${entryId}/installment-receipt/matrix` },
            { label: 'Kuitansi Thermal', icon: 'receipt', url: `/accounting/journal-entries/${entryId}/installment-receipt/thermal` },
        );
    } else if (row.source_type === 'legacy_transaksi') {
        documents.push(
            { label: 'Kuitansi', icon: 'receipt', url: `/accounting/journal-entries/${entryId}/installment-receipt` },
            { label: 'Kuitansi Thermal', icon: 'receipt', url: `/accounting/journal-entries/${entryId}/installment-receipt/thermal` },
        );
    }

    documents.push(
        { label: 'Bukti Kas Masuk', icon: 'receipt_long', url: `/accounting/journals/${entryId}/cash-evidence/BKM` },
        { label: 'Bukti Kas Keluar', icon: 'receipt_long', url: `/accounting/journals/${entryId}/cash-evidence/BKK` },
        { label: 'Bukti Memorial', icon: 'receipt_long', url: `/accounting/journals/${entryId}/cash-evidence/BM` },
        { label: 'Cetak Jurnal', icon: 'description', url: `/accounting/journals/${entryId}/print` },
    );

    return documents;
}

function openDocuments(row) {
    documentMenuTarget.value = row;
    documentMenuOpen.value = true;
}

const documentMenuItems = computed(() => documentMenuTarget.value ? journalDocuments(documentMenuTarget.value) : []);

function apply(page = 1) {
    if (syncing.value) return;
    router.get(
        '/accounting/journals',
        {
            from: from.value,
            to: to.value,
            q: q.value || undefined,
            source: source.value === 'all' ? undefined : source.value,
            page,
        },
        { preserveState: false, preserveScroll: true, replace: true },
    );
}

let searchTimer;
watch(q, () => {
    if (syncing.value) return;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => apply(1), 350);
});
watch([from, to, source], () => {
    if (syncing.value) return;
    apply(1);
});

const sourceLabel = computed(() => {
    const map = Object.fromEntries(props.sourceOptions.map((o) => [o.value, o.label]));
    return (value) => map[value] || value || '—';
});

// Single Reverse modal
const reverseOpen = ref(false);
const reverseTarget = ref(null);
const reverseForm = useForm({
    reversal_date: new Date().toISOString().slice(0, 10),
    reason: '',
});

function openReverse(row) {
    reverseTarget.value = row;
    reverseForm.reversal_date = new Date().toISOString().slice(0, 10);
    reverseForm.reason = `Pembatalan jurnal #${row.id}`;
    reverseForm.clearErrors();
    reverseOpen.value = true;
}

function submitReverse() {
    if (!reverseTarget.value) return;
    reverseForm.post(`/accounting/journals/${reverseTarget.value.row_id}/reverse`, {
        preserveScroll: true,
        onSuccess: () => {
            reverseOpen.value = false;
            reverseTarget.value = null;
            selectedRowIds.value = selectedRowIds.value.filter((id) => id !== reverseTarget.value?.row_id);
        },
    });
}

// Bulk Reverse modal
const bulkReverseOpen = ref(false);
const bulkReverseForm = useForm({
    entry_ids: [],
    reversal_date: new Date().toISOString().slice(0, 10),
    reason: '',
});

function openBulkReverse() {
    if (selectedReversableRowIds.value.length === 0) return;
    bulkReverseForm.entry_ids = [...selectedReversableRowIds.value];
    bulkReverseForm.reversal_date = new Date().toISOString().slice(0, 10);
    bulkReverseForm.reason = `Pembatalan massal ${selectedReversableRowIds.value.length} transaksi`;
    bulkReverseForm.clearErrors();
    bulkReverseOpen.value = true;
}

function submitBulkReverse() {
    bulkReverseForm.entry_ids = [...selectedReversableRowIds.value];
    bulkReverseForm.post('/accounting/journals/bulk-reverse', {
        preserveScroll: true,
        onSuccess: () => {
            bulkReverseOpen.value = false;
            selectedRowIds.value = [];
        },
    });
}

function printSelectedDocuments() {
    if (selectedRowIds.value.length === 0 || selectedRowIds.value.length > 50) return;

    const parameters = new URLSearchParams();
    selectedRowIds.value.forEach((rowId) => parameters.append('row_ids[]', String(rowId)));

    window.open(`/accounting/journals/cash-evidence-batch?${parameters.toString()}`, '_blank', 'noopener');
}
</script>

<template>
    <Head title="Daftar Jurnal" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-xs font-medium uppercase tracking-[0.18em] text-on-surface-variant">Transaksi</p>
                    <h1 class="mt-1 text-2xl font-medium text-primary">Daftar Jurnal</h1>
                    <p class="text-sm text-on-surface-variant">Daftar seluruh transaksi yang sudah tercatat. Jika ada kekeliruan, batalkan transaksi agar pembukuan tetap rapi dan seimbang.</p>
                </div>
                <AppHeaderActions :items="headerActions" />
            </header>

            <AppCard>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <AppDatePicker v-model="from" mode="day" label="Dari tanggal" />
                    <AppDatePicker v-model="to" mode="day" label="Sampai tanggal" />
                    <SmartSelect v-model="source" label="Sumber jurnal" :options="sourceOptions" />
                    <AppInput
                        v-model="q"
                        icon="search"
                        placeholder="No. jurnal, ID, atau uraian…"
                    />
                </div>
            </AppCard>

            <!-- Floating / Inline Bulk Action Toolbar -->
            <div
                v-if="selectedRowIds.length > 0"
                class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-error/30 bg-error-container/20 px-4 py-3 shadow-sm"
            >
                <div class="flex items-center gap-3">
                    <span class="inline-flex size-7 items-center justify-center rounded-full bg-error text-xs font-medium text-on-error">
                        {{ selectedRowIds.length }}
                    </span>
                    <div>
                        <p class="text-sm font-medium text-primary">{{ selectedRowIds.length }} transaksi terpilih</p>
                        <p class="text-xs text-on-surface-variant">Total: {{ formatMoney(selectedTotalAmount) }}</p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <AppButton
                        type="button"
                        variant="secondary"
                        size="compact"
                        icon="print"
                        @click="printSelectedDocuments"
                    >
                        Cetak Dokumen Terpilih
                    </AppButton>
                    <AppButton
                        type="button"
                        variant="ghost"
                        size="compact"
                        @click="selectedRowIds = []"
                    >
                        Batal Pilih
                    </AppButton>
                    <AppButton
                        v-if="allowReverse && selectedReversableRowIds.length > 0"
                        type="button"
                        variant="danger"
                        size="compact"
                        icon="delete_sweep"
                        @click="openBulkReverse"
                    >
                        Batalkan Transaksi Terpilih
                    </AppButton>
                </div>
            </div>

            <AppCard :padded="false">
                <div class="p-4">
                    <SmartDataTable
                        :rows="rows"
                        :columns="columns"
                        :pagination="pagination"
                        url="/accounting/journals"
                        :search="q"
                        search-placeholder="Cari jurnal..."
                        search-label="Cari jurnal"
                        empty-title="Tidak ada transaksi jurnal"
                        empty-description="Tidak ada transaksi jurnal untuk periode ini."
                    >
                        <template #cell-selected="{ row }">
                            <AppCheckbox
                                v-model="selectedRowIds"
                                :value="row.row_id"
                                :aria-label="`Pilih jurnal #${row.id}`"
                            />
                        </template>
                        <template #cell-journal_number="{ row }">
                            <span class="font-medium text-primary">{{ row.journal_number }}</span>
                            <span class="block text-[11px] text-on-surface-variant">#{{ row.id }}</span>
                        </template>
                        <template #cell-transaction_date="{ row }">
                            <span class="text-xs text-on-surface-variant">{{ formatDate(row.transaction_date) }}</span>
                        </template>
                        <template #cell-source_type="{ row }">
                            <span class="text-xs font-medium text-primary">{{ sourceLabel(row.source_type) }}</span>
                        </template>
                        <template #cell-description="{ row }">
                            <p class="font-medium text-primary">{{ row.description || '—' }}</p>
                            <p v-if="row.is_reversal && row.source_row_id" class="mt-0.5 text-xs text-on-surface-variant">
                                Pembalik dari jurnal <span class="font-medium text-primary">#{{ row.source_row_id }}</span>
                            </p>
                            <p v-else-if="row.already_reversed && row.reversal" class="mt-0.5 text-xs text-error">
                                Telah dibatalkan oleh jurnal <span class="font-medium">#{{ row.reversal.id }}</span>
                            </p>
                        </template>
                        <template #cell-amount="{ row }">
                            <span class="font-mono text-sm font-medium text-primary">{{ formatMoney(row.amount) }}</span>
                        </template>
                        <template #cell-status="{ row }">
                            <AppBadge v-if="row.is_reversal" tone="warning">Transaksi Pembatalan</AppBadge>
                            <AppBadge v-else-if="row.already_reversed" tone="error">Dibatalkan</AppBadge>
                            <AppBadge v-else tone="success">Tercatat</AppBadge>
                        </template>
                        <template #actions="{ row }">
                            <div class="inline-flex items-center gap-1">
                                <AppButton
                                    variant="ghost"
                                    size="compact"
                                    icon="description"
                                    @click="openDocuments(row)"
                                >
                                    Dokumen
                                </AppButton>
                                <a
                                    v-if="can('journals.create') && allowReverse && row.can_edit"
                                    :href="`/accounting/journals/${row.row_id}/edit`"
                                    class="rounded-lg px-2 py-1 text-xs font-medium text-warning hover:bg-warning/10"
                                    title="Koreksi jurnal (reverse + buat baru)"
                                >
                                    Edit
                                </a>
                                <AppButton
                                    v-if="allowReverse && row.can_reverse"
                                    type="button"
                                    variant="ghost"
                                    size="compact"
                                    icon="undo"
                                    class="!min-h-0 !px-2 !text-error"
                                    title="Hapus / batalkan transaksi lewat jurnal pembalik"
                                    @click="openReverse(row)"
                                >
                                    Hapus
                                </AppButton>
                            </div>
                        </template>
                    </SmartDataTable>
                </div>
            </AppCard>

            <!-- Single Reverse Modal -->
            <AppModal v-model="reverseOpen" title="Hapus transaksi (reverse)">
                <form class="space-y-4" @submit.prevent="submitReverse">
                    <p class="text-sm text-on-surface-variant">
                        Jurnal <span class="font-medium text-primary">#{{ reverseTarget?.id }}</span>
                        tidak dihapus begitu saja agar catatan keuangan tetap rapi dan transparan. Sistem akan otomatis mencatat jurnal pembalik (pembatalan).
                    </p>
                    <p v-if="reverseTarget" class="rounded-lg bg-surface-container-low px-3 py-2 text-sm">
                        {{ reverseTarget.description || '—' }}
                        · {{ formatMoney(reverseTarget.amount) }}
                    </p>
                    <AppDatePicker v-model="reverseForm.reversal_date" mode="day" label="Tanggal Pembatalan" required />
                    <AppTextarea
                        v-model="reverseForm.reason"
                        label="Alasan pembatalan"
                        :error="reverseForm.errors.reason"
                        placeholder="Salah nominal / salah akun / transaksi dibatalkan…"
                    />
                    <div class="flex justify-end gap-2">
                        <AppButton type="button" variant="secondary" @click="reverseOpen = false">Batal</AppButton>
                        <AppButton type="submit" variant="danger" icon="undo" :loading="reverseForm.processing">
                            Hapus (Reverse)
                        </AppButton>
                    </div>
                </form>
            </AppModal>

            <!-- Bulk Reverse Modal -->
            <AppModal v-model="bulkReverseOpen" title="Hapus transaksi terpilih (reverse massal)">
                <form class="space-y-4" @submit.prevent="submitBulkReverse">
                    <p class="text-sm text-on-surface-variant">
                        Sebanyak <span class="font-medium text-primary">{{ selectedReversableRowIds.length }} transaksi</span>
                        (Total nominal <span class="font-medium text-primary">{{ formatMoney(selectedReversableTotalAmount) }}</span>)
                        akan dibatalkan secara bersamaan dengan membuat transaksi pembalik. Data transaksi asli tetap tersimpan agar riwayat pembukuan tetap lengkap.
                    </p>
                    <AppDatePicker v-model="bulkReverseForm.reversal_date" mode="day" label="Tanggal Pembatalan" required />
                    <AppTextarea
                        v-model="bulkReverseForm.reason"
                        label="Alasan pembatalan massal"
                        :error="bulkReverseForm.errors.reason"
                        placeholder="Alasan pembatalan transaksi terpilih…"
                    />
                    <div class="flex justify-end gap-2">
                        <AppButton type="button" variant="secondary" @click="bulkReverseOpen = false">Batal</AppButton>
                        <AppButton type="submit" variant="danger" icon="delete_sweep" :loading="bulkReverseForm.processing">
                            Hapus {{ selectedReversableRowIds.length }} Transaksi
                        </AppButton>
                    </div>
                </form>
            </AppModal>

            <AppModal v-model="documentMenuOpen" :title="`Dokumen Jurnal #${documentMenuTarget?.id || ''}`" size="sm">
                <div class="grid gap-2">
                    <a
                        v-for="documentItem in documentMenuItems"
                        :key="documentItem.url"
                        :href="documentItem.url"
                        target="_blank"
                        rel="noopener"
                    >
                        <AppButton variant="secondary" size="compact" class="w-full justify-start" :icon="documentItem.icon">
                            {{ documentItem.label }}
                        </AppButton>
                    </a>
                </div>
            </AppModal>
        </div>
    </AuthenticatedLayout>
</template>
