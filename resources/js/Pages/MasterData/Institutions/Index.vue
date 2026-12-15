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
    institutions: { type: Object, required: true },
    search: { type: String, default: '' },
    perPage: { type: Number, default: 15 },
    sort: { type: String, default: 'name' },
    direction: { type: String, default: 'asc' },
});

const columns = [
    { key: 'name', label: 'Nama Lembaga', sortable: true },
    { key: 'village', label: 'Desa & Pimpinan' },
    { key: 'is_active', label: 'Status' },
];
const rowHref = (row) => `/master-data/institutions/${row.row_id}`;

const csvColumns = ['nama', 'desa', 'nomor_identitas', 'pimpinan', 'penanggungjawab', 'alamat', 'no_hp', 'status'];
const csvActions = ref(null);

function exportCsv() {
    csvActions.value?.exportCsv();
}

function openCsvImport() {
    csvActions.value?.openImport();
}

const headerActions = computed(() => can('institutions.manage') ? [
    { key: 'create', label: 'Tambah Lembaga', icon: 'add', variant: 'primary', href: '/master-data/institutions/create' },
    { key: 'export', label: 'Export CSV', icon: 'download', onSelect: exportCsv },
    { key: 'import', label: 'Import CSV', icon: 'upload', onSelect: openCsvImport },
] : []);
</script>

<template>
    <Head title="Lembaga Lain" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h1 class="text-2xl font-medium text-primary">Lembaga Lain</h1>
                    <p class="mt-1 text-on-surface-variant">Kelola lembaga penerima layanan di luar anggota dan kelompok.</p>
                </div>
                <AppHeaderActions v-if="can('institutions.manage')" :items="headerActions" />
            </header>
            <div class="hidden">
                <CsvImportExport
                    ref="csvActions"
                    export-url="/master-data/institutions/export"
                    import-url="/master-data/institutions/import"
                    :columns="csvColumns"
                    title="Impor Lembaga Lain"
                    hint="nomor_identitas wajib & unik. status: aktif/nonaktif. Duplikat nomor identitas dilewati."
                />
            </div>
            <AppCard :padded="false">
                <div class="p-6">
                    <SmartDataTable
                        :rows="institutions.data"
                        :columns="columns"
                        :pagination="institutions"
                        url="/master-data/institutions"
                        :search="search"
                        :per-page="perPage"
                        :sort="sort"
                        :direction="direction"
                        :row-href="rowHref"
                        search-label="Cari lembaga"
                        search-placeholder="Kode, nama, atau nomor identitas"
                        empty-title="Belum ada lembaga"
                        empty-description="Tambahkan lembaga lain untuk mulai mengelola master data."
                    >
                        <template #cell-name="{ row }">
                            <span class="font-medium text-primary">{{ row.name }}</span>
                            <span class="block text-xs text-on-surface-variant">{{ row.code || '—' }} · {{ row.institution_identity_number || '—' }}</span>
                        </template>
                        <template #cell-village="{ row }">
                            <span>{{ row.village?.name || '—' }}</span>
                            <span class="block text-xs text-on-surface-variant">{{ row.leader_name || 'Tanpa pimpinan' }}</span>
                        </template>
                        <template #cell-is_active="{ row }">
                            <AppBadge :tone="row.is_active ? 'success' : 'neutral'">
                                {{ row.is_active ? 'Aktif' : 'Nonaktif' }}
                            </AppBadge>
                        </template>
                    </SmartDataTable>
                </div>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
