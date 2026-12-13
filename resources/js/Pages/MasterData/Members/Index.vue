<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppIcon from '../../../Components/AppIcon.vue';
import AppIconButton from '../../../Components/AppIconButton.vue';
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

const actionsOpen = ref(false);
const actionsRef = ref(null);
const csvActions = ref(null);

function toggleActions() {
    actionsOpen.value = ! actionsOpen.value;
}

function exportCsv() {
    actionsOpen.value = false;
    csvActions.value?.exportCsv();
}

function openCsvImport() {
    actionsOpen.value = false;
    csvActions.value?.openImport();
}

function handleClickOutside(event) {
    if (! actionsOpen.value) return;
    const path = event.composedPath ? event.composedPath() : [];
    if (actionsRef.value && (actionsRef.value.contains(event.target) || path.includes(actionsRef.value))) return;
    actionsOpen.value = false;
}

onMounted(() => document.addEventListener('click', handleClickOutside));
onBeforeUnmount(() => document.removeEventListener('click', handleClickOutside));
</script>

<template>
    <Head title="Anggota" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h1 class="text-2xl font-bold text-primary">Anggota</h1>
                    <p class="mt-1 text-on-surface-variant">Kelola data anggota tenant.</p>
                </div>
                <div v-if="can('members.manage')" class="flex items-center gap-2">
                    <Link href="/master-data/members/create"><AppButton icon="add">Tambah Anggota</AppButton></Link>
                    <div ref="actionsRef" class="relative" @click.stop>
                        <AppIconButton name="more_vert" tooltip="Aksi lainnya" aria-label="Aksi lainnya" @click="toggleActions" />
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
                                    @click="exportCsv"
                                >
                                    <AppIcon name="download" class="text-lg text-on-surface-variant" />
                                    Export CSV
                                </button>
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm font-medium text-primary transition-colors hover:bg-surface-container-low"
                                    @click="openCsvImport"
                                >
                                    <AppIcon name="upload" class="text-lg text-on-surface-variant" />
                                    Import CSV
                                </button>
                            </div>
                        </Transition>
                    </div>
                </div>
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
                            <span class="font-semibold text-primary">{{ row.name }}</span>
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
