<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppHeaderActions from '../../../Components/AppHeaderActions.vue';
import CsvImportExport from '../../../Components/CsvImportExport.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import { useCan } from '../../../composables/useCan';

const { can } = useCan();

defineProps({
    groups: { type: Object, required: true },
    search: { type: String, default: '' },
    perPage: { type: Number, default: 15 },
    sort: { type: String, default: 'name' },
    direction: { type: String, default: 'asc' },
});

const columns = [
    { key: 'name', label: 'Nama & Kode', sortable: true },
    { key: 'village', label: 'Desa & Anggota' },
    { key: 'status', label: 'Ketua & Status', sortable: true },
];
const rowHref = (row) => `/master-data/groups/${row.row_id}`;

const csvColumns = ['nama', 'desa', 'alamat', 'no_hp', 'tanggal_berdiri', 'status'];
const csvActions = ref(null);

function exportCsv() {
    csvActions.value?.exportCsv();
}

function openCsvImport() {
    csvActions.value?.openImport();
}

const headerActions = computed(() => can('groups.manage') ? [
    { key: 'create', label: 'Tambah Kelompok', icon: 'add', variant: 'primary', href: '/master-data/groups/create' },
    { key: 'export', label: 'Export CSV', icon: 'download', onSelect: exportCsv },
    { key: 'import', label: 'Import CSV', icon: 'upload', onSelect: openCsvImport },
] : []);
</script>

<template>
    <Head title="Kelompok" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div><h1 class="text-2xl font-medium text-primary">Kelompok</h1><p class="mt-1 text-on-surface-variant">Kelola data, anggota, dan pengurus kelompok.</p></div>
                <AppHeaderActions v-if="can('groups.manage')" :items="headerActions" />
            </header>
            <div class="hidden">
                <CsvImportExport
                    ref="csvActions"
                    export-url="/master-data/groups/export"
                    import-url="/master-data/groups/import"
                    :columns="csvColumns"
                    title="Impor Kelompok"
                    hint="Import minimal: hanya shell kelompok. Anggota & pengurus dilengkapi lewat form edit. Duplikat nama+desa dilewati."
                />
            </div>
            <AppCard :padded="false">
                <div class="p-6">
                    <SmartDataTable :rows="groups.data" :columns="columns" :pagination="groups" url="/master-data/groups" :search="search" :per-page="perPage" :sort="sort" :direction="direction" :row-href="rowHref" search-label="Cari kelompok" search-placeholder="Kode, nama, atau desa" empty-title="Belum ada kelompok" empty-description="Tambahkan kelompok untuk mulai mengelola anggota dan pengurus.">
                        <template #cell-name="{ row }">
                            <span class="font-medium text-primary">{{ row.name }}</span>
                            <span class="block text-xs text-on-surface-variant">{{ row.code || 'Tanpa kode' }}</span>
                        </template>
                        <template #cell-village="{ row }">
                            <span>{{ row.village?.name || '—' }}</span>
                            <span class="block text-xs text-on-surface-variant">{{ row.members_count }} anggota</span>
                        </template>
                        <template #cell-status="{ row }">
                            <span>{{ row.chair || '—' }}</span>
                            <span class="mt-0.5 block text-xs text-on-surface-variant">Berdiri {{ row.established_at || '—' }}</span>
                            <span class="mt-1 block">
                                <AppBadge :tone="row.status === 'active' ? 'success' : 'neutral'">
                                    {{ row.status === 'active' ? 'Aktif' : 'Tidak aktif' }}
                                </AppBadge>
                            </span>
                        </template>
                    </SmartDataTable>
                </div>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
