<script setup>
import AppIcon from '../../../Components/AppIcon.vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppWindow from './AppWindow.vue';
import { useMoney } from '../../../composables/useMoney.js';

/** Tangkapan antarmuka: papan alur pinjaman dari pengajuan sampai pencairan. */
const { money } = useMoney();

const columns = [
    {
        title: 'Verifikasi lapangan',
        tone: 'warning-soft',
        items: [
            { code: 'SPK-2025-0142', group: 'Kelompok Melati III', amount: 48000000, status: 'Menunggu tinjauan' },
            { code: 'SPK-2025-0143', group: 'Kelompok Kenanga', amount: 30000000, status: 'Berjadwal' },
        ],
    },
    {
        title: 'Sidang MAD',
        tone: 'info-soft',
        items: [
            { code: 'SPK-2025-0139', group: 'Kelompok Mawar IV', amount: 60000000, status: 'Disetujui' },
        ],
    },
    {
        title: 'Pencairan',
        tone: 'success-soft',
        items: [
            { code: 'SPK-2025-0135', group: 'Kelompok Anggrek', amount: 36000000, status: 'Cair' },
        ],
    },
];
</script>

<template>
    <AppWindow title="Papan alur" active-section="pinjaman" context="breadcrumb">
        <div class="grid grid-cols-1 gap-3">
            <section v-for="column in columns" :key="column.title" class="rounded-lg bg-surface-container-lowest p-3">
                <div class="mb-2 flex items-center justify-between gap-2">
                    <h4 class="text-xs font-medium text-primary">{{ column.title }}</h4>
                    <AppBadge :tone="column.tone">{{ column.items.length }}</AppBadge>
                </div>
                <div class="space-y-2">
                    <article
                        v-for="item in column.items"
                        :key="item.code"
                        class="rounded-lg border border-outline-variant bg-surface-container-lowest p-2.5 transition-colors hover:border-primary/40 hover:bg-surface-container-low"
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="flex items-center gap-1.5 font-mono text-[11px] font-medium tabular-nums text-on-surface-variant">
                                    <AppIcon name="receipt_long" class="text-sm" />
                                    {{ item.code }}
                                </p>
                                <p class="text-xs font-medium leading-tight text-on-surface">{{ item.group }}</p>
                            </div>
                            <div class="shrink-0 text-right">
                                <p class="font-mono text-xs font-medium tabular-nums whitespace-nowrap text-on-surface">{{ money(item.amount) }}</p>
                                <p class="text-[11px] whitespace-nowrap text-on-surface-variant">{{ item.status }}</p>
                            </div>
                        </div>
                    </article>
                </div>
            </section>
        </div>
    </AppWindow>
</template>
