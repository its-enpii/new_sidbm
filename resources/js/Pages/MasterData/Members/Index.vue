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
    members: { type: Object, required: true },
    search: { type: String, default: '' },
    perPage: { type: Number, default: 15 },
    sort: { type: String, default: 'name' },
    direction: { type: String, default: 'asc' },
});

const columns = [
    { key: 'nik', label: 'NIK', sortable: true },
    { key: 'name', label: 'Nama Anggota', sortable: true },
    { key: 'village', label: 'Desa & Kontak' },
    { key: 'registered_at', label: 'Terdaftar & Status', sortable: true },
];
const rowHref = (row) => `/master-data/members/${row.row_id}`;

const csvColumns = ['nik', 'nama', 'jenis_kelamin', 'alamat', 'desa', 'no_hp', 'status'];
const statusLabels = { active: 'Aktif', exited: 'Keluar', deceased: 'Meninggal' };

const csvActions = ref(null);

function exportCsv() {
    csvActions.value?.exportCsv();
}

function openCsvImport() {
    csvActions.value?.openImport();
}

const headerActions = computed(() => can('members.manage') ? [
    { key: 'create', label: 'Tambah Anggota', icon: 'add', variant: 'primary', href: '/master-data/members/create' },
    { key: 'export', label: 'Export CSV', icon: 'download', onSelect: exportCsv },
    { key: 'import', label: 'Import CSV', icon: 'upload', onSelect: openCsvImport },
] : []);
</script>

<template>
    <Head title="Anggota" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h1 class="text-2xl font-medium text-primary">Anggota</h1>
                    <p class="mt-1 text-on-surface-variant">Kelola data anggota tenant.</p>
                </div>
                <AppHeaderActions v-if="can('members.manage')" :items="headerActions" />
            </header>
            <div class="hidden">
                <CsvImportExport
                    ref="csvActions"
                    export-url="/master-data/members/export"
                    import-url="/master-data/members/import"
                    :columns="csvColumns"
                    title="Impor Anggota"
                    hint="Kolom minimal. jenis_kelamin: L/P. desa = nama desa aktif. NIK duplikat dilewati."
                />
            </div>
            <AppCard :padded="false"><div class="p-6"><SmartDataTable :rows="members.data" :columns="columns" :pagination="members" url="/master-data/members" :search="search" :per-page="perPage" :sort="sort" :direction="direction" :row-href="rowHref" search-label="Cari anggota" search-placeholder="NIK, nama, atau nomor HP" empty-title="Belum ada anggota" empty-description="Tambahkan anggota untuk mulai mengelola data anggota."><template #cell-name="{ row }">
                            <span class="font-medium text-primary">{{ row.name }}</span>
                        </template>
                        <template #cell-village="{ row }">
                            <span>{{ row.village?.name || '—' }}</span>
                            <span class="block text-xs text-on-surface-variant">{{ row.phone || 'Tanpa nomor HP' }}</span>
                        </template>
                        <template #cell-registered_at="{ row }">
                            <span>{{ row.registered_at || '—' }}</span>
                            <span class="mt-1 block">
                                <AppBadge :tone="row.status === 'active' ? 'success' : 'neutral'">
                                    {{ statusLabels[row.status] || row.status }}
                                </AppBadge>
                            </span>
                        </template>
                    </SmartDataTable>
                </div>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
