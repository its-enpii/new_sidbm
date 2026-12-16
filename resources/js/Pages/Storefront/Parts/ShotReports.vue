<script setup>
import AppIcon from '../../../Components/AppIcon.vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppWindow from './AppWindow.vue';

/** Tangkapan antarmuka: daftar laporan baku dan tombol LPJ Pack tahunan. */
const reports = [
    { code: 'LPP', label: 'Laporan perkembangan pemanfaat' },
    { code: 'AGING', label: 'Daftar tunggakan per umur' },
    { code: 'NERACA', label: 'Neraca SAK EP' },
    { code: 'LR', label: 'Laba rugi' },
    { code: 'AK', label: 'Arus kas' },
    { code: 'EKUITAS', label: 'Perubahan ekuitas' },
];
</script>

<template>
    <AppWindow title="Berkas laporan" active-section="laporan" context="chip">
        <div class="mb-3 flex items-center justify-between gap-2">
            <p class="text-xs font-medium text-primary">17 format laporan baku</p>
            <AppBadge tone="primary-soft">SAK EP</AppBadge>
        </div>

        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <div
                v-for="report in reports"
                :key="report.code"
                class="flex items-center gap-2.5 rounded-lg border border-outline-variant bg-surface-container-lowest p-2.5 transition-colors hover:border-primary/40 hover:bg-surface-container-low"
            >
                <span class="grid size-7 shrink-0 place-items-center rounded-lg bg-surface-container-low text-on-surface-variant">
                    <AppIcon name="description" class="text-base" />
                </span>
                <div class="min-w-0">
                    <p class="font-mono text-xs font-medium tabular-nums text-on-surface">{{ report.code }}</p>
                    <p class="text-[11px] leading-tight text-on-surface-variant">{{ report.label }}</p>
                </div>
            </div>
        </div>

        <div class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-outline-variant bg-surface-container-low p-3">
            <div>
                <p class="text-xs font-medium text-primary">LPJ Pack tahunan</p>
                <p class="text-[11px] text-on-surface-variant">Semua laporan digabung jadi satu berkas.</p>
            </div>
            <AppButton variant="primary" size="compact" icon="folder_zip">Unduh LPJ Pack</AppButton>
        </div>
    </AppWindow>
</template>
