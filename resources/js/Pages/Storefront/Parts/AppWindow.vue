<script setup>
import AppIcon from '../../../Components/AppIcon.vue';

/**
 * Kerangka "jendela aplikasi" untuk tangkapan antarmuka di etalase publik.
 *
 * Bingkai ini menyusun bar atas (3 titik netral), sidebar mini, dan area
 * konten. Semua elemen di dalamnya adalah komponen katalog SIDBM, bukan
 * gambar. Sudut kanan atas membawa label "Data contoh" supaya pengunjung
 * paham bahwa isinya ilustrasi, bukan angka nyata.
 *
 * Bar atas bervariasi menurut `context` (tab / breadcrumb / chip) supaya
 * tiap tangkapan punya karakter sendiri tanpa menambah warna baru.
 */
defineProps({
    title: { type: String, required: true },
    activeSection: { type: String, default: '' },
    context: {
        type: String,
        default: 'plain',
        validator: (value) => ['plain', 'tabs', 'breadcrumb', 'chip'].includes(value),
    },
});

const sidebarItems = [
    { key: 'beranda', icon: 'space_dashboard', label: 'Beranda' },
    { key: 'pinjaman', icon: 'account_balance_wallet', label: 'Pinjaman' },
    { key: 'kasir', icon: 'point_of_sale', label: 'Kasir' },
    { key: 'laporan', icon: 'description', label: 'Laporan' },
];

const headerTabs = ['Beranda', 'Pinjaman', 'Kasir', 'Laporan'];
const breadcrumb = ['Kasir', 'Pinjaman'];
</script>

<template>
    <div class="overflow-hidden rounded-xl border border-outline-variant bg-surface-container-lowest card-shadow transition-colors hover:border-primary/40">
        <!-- Bar atas jendela: 3 titik netral abu + penanda konteks -->
        <div class="flex items-center gap-2 border-b border-outline-variant bg-surface-container-low px-4 py-3">
            <span class="size-2.5 rounded-full bg-outline-variant" aria-hidden="true" />
            <span class="size-2.5 rounded-full bg-outline-variant" aria-hidden="true" />
            <span class="size-2.5 rounded-full bg-outline-variant" aria-hidden="true" />

            <!-- Tab segment mini -->
            <nav v-if="context === 'tabs'" class="ml-2 flex items-center gap-1" aria-hidden="true">
                <span
                    v-for="(tab, index) in headerTabs"
                    :key="tab"
                    class="rounded-md px-2 py-0.5 text-[11px] font-semibold"
                    :class="index === 1 ? 'bg-primary-container text-on-primary-container' : 'text-on-surface-variant'"
                >
                    {{ tab }}
                </span>
            </nav>

            <!-- Breadcrumb pendek -->
            <nav v-else-if="context === 'breadcrumb'" class="ml-2 flex items-center gap-1.5 truncate text-[11px] font-semibold text-on-surface-variant" aria-hidden="true">
                <span v-for="(crumb, index) in breadcrumb" :key="crumb" class="flex items-center gap-1.5">
                    <AppIcon v-if="index > 0" name="chevron_right" class="text-sm text-outline" />
                    <span :class="index === breadcrumb.length - 1 ? 'text-primary' : ''">{{ crumb }}</span>
                </span>
            </nav>

            <!-- Chip ringkas -->
            <span v-else-if="context === 'chip'" class="ml-2 rounded-md bg-surface-container px-2 py-0.5 text-[11px] font-semibold text-on-surface-variant">
                17 format
            </span>

            <!-- Label judul biasa -->
            <span v-else class="ml-2 truncate text-xs font-semibold text-on-surface-variant">{{ title }}</span>

            <span class="ml-auto shrink-0 rounded-full bg-surface-container px-2.5 py-0.5 text-[11px] font-semibold text-on-surface-variant">
                Data contoh
            </span>
        </div>

        <div class="flex min-h-[18rem]">
            <!-- Sidebar mini -->
            <nav class="hidden w-40 shrink-0 flex-col gap-1 border-r border-outline-variant bg-surface-container-lowest p-3 sm:flex" aria-hidden="true">
                <div class="mb-2 flex items-center gap-2 px-1">
                    <span class="grid size-7 place-items-center rounded-lg bg-primary text-on-primary">
                        <AppIcon name="account_balance" class="text-base" />
                    </span>
                    <span class="text-xs font-bold text-primary">SIDBM Next</span>
                </div>
                <span
                    v-for="item in sidebarItems"
                    :key="item.key"
                    class="flex items-center gap-2 rounded-lg px-2 py-1.5 text-xs font-semibold transition-colors"
                    :class="item.key === activeSection ? 'bg-primary-container text-on-primary-container' : 'text-on-surface-variant hover:bg-surface-container'"
                >
                    <AppIcon :name="item.icon" class="text-base" />
                    {{ item.label }}
                </span>
            </nav>

            <!-- Konten -->
            <div class="min-w-0 flex-1 bg-surface p-4">
                <slot />
            </div>
        </div>
    </div>
</template>
