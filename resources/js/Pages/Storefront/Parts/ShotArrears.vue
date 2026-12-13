<script setup>
import AppIcon from '../../../Components/AppIcon.vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppWindow from './AppWindow.vue';
import { useMoney } from '../../../composables/useMoney.js';

/** Tangkapan antarmuka: daftar tunggakan per umur beserta kolektibilitas 1–4 beserta surat peringatan. */
const { money } = useMoney();

const rows = [
    { code: 'SPK-2025-0098', group: 'Kelompok Melati III', days: 5, amount: 4250000, kol: 'KOL 1', label: 'Lancar', tone: 'success-soft', sp: null },
    { code: 'SPK-2025-0071', group: 'Kelompok Mawar IV', days: 62, amount: 7350000, kol: 'KOL 2', label: 'Kurang lancar', tone: 'warning-soft', sp: 'SP1' },
    { code: 'SPK-2025-0054', group: 'Kelompok Kenanga', days: 121, amount: 9900000, kol: 'KOL 3', label: 'Diragukan', tone: 'warning-soft', sp: 'SP2' },
    { code: 'SPK-2025-0033', group: 'Kelompok Anggrek', days: 204, amount: 12450000, kol: 'KOL 4', label: 'Macet', tone: 'error-soft', sp: 'SP3' },
];
</script>

<template>
    <AppWindow title="Kolektibilitas" active-section="pinjaman" context="plain">
        <div class="mb-3 flex items-center justify-between gap-2">
            <p class="text-xs font-medium text-primary">Daftar tunggakan per umur</p>
            <AppBadge tone="error-soft">4 perlu tindak lanjut</AppBadge>
        </div>

        <div class="space-y-2">
            <div
                v-for="row in rows"
                :key="row.code"
                class="rounded-lg border border-outline-variant bg-surface-container-lowest p-2.5 transition-colors hover:border-primary/40 hover:bg-surface-container-low"
            >
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="flex items-center gap-1.5 font-mono text-[11px] font-medium tabular-nums text-on-surface-variant">
                            <AppIcon name="receipt_long" class="text-sm" />
                            {{ row.code }}
                        </p>
                        <p class="text-xs font-medium leading-tight text-on-surface">{{ row.group }}</p>
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="font-mono text-[11px] tabular-nums whitespace-nowrap text-on-surface-variant">{{ row.days }} hari</p>
                        <p class="font-mono text-xs font-medium tabular-nums whitespace-nowrap text-on-surface">{{ money(row.amount) }}</p>
                    </div>
                </div>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="row.tone">{{ row.kol }} · {{ row.label }}</AppBadge>
                    <AppBadge :tone="row.sp ? 'error' : 'neutral'">{{ row.sp ?? 'Tanpa SP' }}</AppBadge>
                </div>
            </div>
        </div>

        <p class="mt-3 flex items-start gap-2 text-[11px] leading-relaxed text-on-surface-variant">
            <AppIcon name="info" class="text-sm text-outline" />
            Kolektibilitas dan SP1–SP3 dihitung otomatis dari umur tunggakan; CKPN mengikuti hasilnya.
        </p>
    </AppWindow>
</template>
