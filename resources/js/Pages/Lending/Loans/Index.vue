<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppIcon from '../../../Components/AppIcon.vue';
import AppIconButton from '../../../Components/AppIconButton.vue';
import AppInput from '../../../Components/AppInput.vue';
import AppTabs from '../../../Components/AppTabs.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import LoanKanbanBoard from '../../../Components/LoanKanbanBoard.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';
import { useConfirm } from '../../../composables/useConfirm';

const { can } = useCan();
const { confirm: confirmAction } = useConfirm();

// Catatan #9: tombol Detail dihapus, klik baris membuka detail.
const rowHref = (row) => `/lending/loans/${row.row_id}`;

async function confirmDelete(row) {
    if (!await confirmAction({
        title: 'Hapus Proposal Pinjaman',
        message: `Apakah Anda yakin ingin menghapus proposal pinjaman ${row.loan_number || '#' + row.row_id}? Data akan dihapus permanen.`,
        confirmText: 'Ya, Hapus',
        variant: 'danger',
    })) return;

    router.delete(`/lending/loans/${row.row_id}`, { preserveScroll: true });
}

const props = defineProps({
    loans: { type: Object, required: true },
    tab: { type: String, default: 'proposal' },
    view: { type: String, default: 'table' },
    kanban: { type: Object, default: () => ({}) },
    disbursementAccounts: { type: Array, default: () => [] },
    today: { type: String, default: '' },
    columns: { type: Array, required: true },
    search: { type: String, default: '' },
    perPage: { type: [Number, String], default: 15 },
    sort: { type: String, default: '' },
    direction: { type: String, default: 'desc' },
});

const tabs = [
    { key: 'proposal', label: 'Proposal' },
    { key: 'verifikasi', label: 'Verifikasi' },
    { key: 'waiting', label: 'Menunggu Cair' },
    { key: 'aktif', label: 'Aktif' },
    { key: 'lunas', label: 'Lunas' },
];

function switchTab(tabKey) {
    router.get('/lending/loans', { tab: tabKey, view: props.view }, { preserveState: false });
}

function switchView(newView) {
    router.get('/lending/loans', { tab: props.tab, view: newView }, { preserveState: false });
}

function refreshBoard() {
    router.get('/lending/loans', { tab: props.tab, view: 'kanban' }, { preserveState: false, preserveScroll: true });
}

const actionsOpen = ref(false);
const actionsRef = ref(null);

function toggleActions() {
    actionsOpen.value = ! actionsOpen.value;
}

function handleClickOutside(event) {
    if (! actionsOpen.value) return;
    const path = event.composedPath ? event.composedPath() : [];
    if (actionsRef.value && (actionsRef.value.contains(event.target) || path.includes(actionsRef.value))) return;
    actionsOpen.value = false;
}

onMounted(() => document.addEventListener('click', handleClickOutside));
onBeforeUnmount(() => document.removeEventListener('click', handleClickOutside));

const moneyFormatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

function formatNumber(value) {
    if (value === null || value === undefined || value === '') return '?';
    return moneyFormatter.format(Number(value));
}

function formatCurrency(value) {
    return new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0 }).format(value);
}

function formatServiceRate(value) {
    return `${Number(value ?? 0).toFixed(2)}%`;
}

function tenorLabel(row) {
    const months = Number(row.term_months || 0);
    if (!months) return '—';
    if (row.principal_frequency === 'weekly') return `${months * 4} minggu`;
    if (row.principal_frequency === 'biweekly') return `${months * 2} minggu`;
    return `${months} bulan`;
}

function tenorMethodLabel(row) {
    const method = { flat: 'Flat', annuity: 'Anuitas', effective: 'Efektif', declining: 'Efektif' }[row.installment_method] || row.installment_method || 'Flat';
    return `${method} · jasa ${formatServiceRate(row.service_rate)}`;
}

function formatDate(value) {
    if (!value) return '?';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '?';
    return new Intl.DateTimeFormat('id-ID', { day: '2-digit', month: 'short', year: 'numeric' }).format(date);
}

const emptyMessages = {
    proposal: { title: 'Belum ada proposal', description: 'Belum ada pengajuan pinjaman kelompok yang baru didaftarkan.' },
    verifikasi: { title: 'Belum ada verifikasi', description: 'Tidak ada pinjaman yang sedang menunggu verifikasi.' },
    waiting: { title: 'Belum ada pinjaman menunggu cair', description: 'Tidak ada pinjaman yang sedang menunggu proses pencairan dana.' },
    aktif: { title: 'Belum ada pinjaman aktif', description: 'Tidak ada pinjaman yang sedang aktif berjalan.' },
    lunas: { title: 'Belum ada pinjaman lunas', description: 'Tidak ada pinjaman yang telah dilunasi.' },
};
</script>

<template>
    <Head title="Tahapan Perguliran" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h1 class="text-2xl font-medium text-primary">Tahapan Perguliran</h1>
                    <p class="mt-1 text-on-surface-variant">Pantau pergerakan pinjaman dari pengajuan hingga pelunasan.</p>
                </div>
                <div class="flex items-center gap-2">
                    <Link v-if="can('loans.propose')" href="/lending/loans/create"><AppButton icon="add">Ajukan Pinjaman</AppButton></Link>
                    <div ref="actionsRef" class="relative" @click.stop>
                        <AppIconButton name="more_vert" aria-label="Aksi lainnya" @click="toggleActions" />
                        <Transition
                            enter-active-class="transition duration-150 ease-out"
                            enter-from-class="transform scale-95 opacity-0 -translate-y-1"
                            enter-to-class="transform scale-100 opacity-100 translate-y-0"
                            leave-active-class="transition duration-100 ease-in"
                            leave-from-class="transform scale-100 opacity-100 translate-y-0"
                            leave-to-class="transform scale-95 opacity-0 -translate-y-1"
                        >
                            <div v-if="actionsOpen" class="absolute right-0 top-12 z-50 w-56 rounded-xl border border-outline-variant bg-surface p-2 shadow-2xl" @click.stop>
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm font-medium text-primary transition-colors hover:bg-surface-container-low"
                                    @click="actionsOpen = false; switchView(view === 'kanban' ? 'table' : 'kanban')"
                                >
                                    <AppIcon :name="view === 'kanban' ? 'table_chart' : 'view_kanban'" class="text-lg text-on-surface-variant" />
                                    {{ view === 'kanban' ? 'Tampilan Tabel' : 'Tampilan Kanban' }}
                                </button>
                            </div>
                        </Transition>
                    </div>
                </div>
            </header>

            <div v-if="view === 'table'" class="border-b border-outline-variant">
                <AppTabs
                    :model-value="tab"
                    :items="tabs"
                    variant="underline"
                    aria-label="Tabs Status Pinjaman"
                    @update:model-value="switchTab($event)"
                />
            </div>

            <template v-if="view === 'kanban'">
                <LoanKanbanBoard
                    :columns="kanban"
                    :disbursement-accounts="disbursementAccounts"
                    :search="search"
                    :today="today"
                    @refresh="refreshBoard"
                />
            </template>

            <AppCard v-else :padded="false">
                <div class="p-6">
                    <SmartDataTable
                        :rows="loans.data"
                        :columns="columns"
                        :pagination="loans"
                        :url="`/lending/loans?tab=${tab}`"
                        :row-href="rowHref"
                        :show-actions="tab === 'proposal'"
                        :search="search"
                        :per-page="perPage"
                        :sort="sort"
                        :direction="direction"
                        search-label="Cari pinjaman"
                        search-placeholder="Cari nama kelompok atau desa"
                        :empty-title="emptyMessages[tab]?.title || 'Belum ada data pinjaman'"
                        :empty-description="emptyMessages[tab]?.description || 'Tidak ditemukan data pinjaman untuk status ini.'"
                    >
                        <template #cell-group="{ row }">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-medium text-primary">{{ row.group_name }}</p>
                                    <span v-if="row.leader_name" class="text-on-surface-variant">| {{ row.leader_name }}</span>
                                    <AppBadge :tone="row.status_badge_tone">{{ row.status_label }}</AppBadge>
                                </div>
                                <p class="mt-0.5 text-xs text-on-surface-variant tabular-nums">Loan ID #{{ row.id ?? row.row_id }}</p>
                            </div>
                        </template>

                        <template #cell-group_address="{ row }">
                            <p class="max-w-[16rem] text-sm text-on-surface-variant">{{ row.group_address || '—' }}</p>
                        </template>

                        <template #cell-tenor="{ row }">
                            <div>
                                <p class="font-medium text-primary">{{ tenorLabel(row) }}</p>
                                <p class="mt-0.5 text-xs text-on-surface-variant">{{ tenorMethodLabel(row) }}</p>
                            </div>
                        </template>

                        <template #cell-principal_amount="{ row }">
                            <span class="tabular-nums font-medium text-primary">{{ formatNumber(row.principal_amount) }}</span>
                        </template>

                        <template #cell-proposed_amount="{ row }">
                            <span class="tabular-nums font-medium text-primary">{{ formatNumber(row.proposed_amount) }}</span>
                        </template>

                        <template #cell-verification_amount="{ row }">
                            <span class="tabular-nums font-medium text-primary">{{ formatNumber(row.verification_amount) }}</span>
                        </template>

                        <template #cell-allocated_amount="{ row }">
                            <span class="tabular-nums font-medium text-primary">{{ formatNumber(row.allocated_amount) }}</span>
                        </template>

                        <template #cell-principal_remaining="{ row }">
                            <span class="tabular-nums font-medium text-primary">{{ formatNumber(row.principal_remaining) }}</span>
                        </template>

                        <template #cell-total_interest_paid="{ row }">
                            <span class="tabular-nums font-medium text-primary">{{ formatNumber(row.total_interest_paid) }}</span>
                        </template>

                        <template #cell-service_rate="{ row }">
                            <span>{{ formatServiceRate(row.service_rate) }}</span>
                        </template>

                        <template #cell-interest_rate="{ row }">
                            <span>{{ formatServiceRate(row.interest_rate) }} ({{ row.installment_method || 'flat' }})</span>
                        </template>

                        <template #cell-proposed_at="{ row }">
                            <span>{{ formatDate(row.proposed_at) }}</span>
                        </template>

                        <template #cell-verified_at="{ row }">
                            <span>{{ formatDate(row.verified_at) }}</span>
                        </template>

                        <template #cell-funded_at="{ row }">
                            <span>{{ formatDate(row.funded_at) }}</span>
                        </template>

                        <template #cell-disbursed_at="{ row }">
                            <span>{{ formatDate(row.disbursed_at) }}</span>
                        </template>

                        <template #cell-completed_at="{ row }">
                            <span>{{ formatDate(row.completed_at) }}</span>
                        </template>

                        <template #cell-next_due_date="{ row }">
                            <span>{{ formatDate(row.next_due_date) }}</span>
                        </template>

                        <template #cell-status="{ row }">
                            <AppBadge :tone="row.status_badge_tone">{{ row.status_label }}</AppBadge>
                        </template>

                        <template #actions="{ row }">
                            <div class="flex items-center justify-end gap-1">
                                <AppButton
                                    v-if="row.status === 'draft' && (can('loans.manage') || can('loans.propose'))"
                                    variant="danger"
                                    size="compact"
                                    icon="delete_outline"
                                    @click="confirmDelete(row)"
                                >
                                    Hapus
                                </AppButton>
                            </div>
                        </template>
                    </SmartDataTable>
                </div>
            </AppCard>
        </div>

    </AuthenticatedLayout>
</template>
