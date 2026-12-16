<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { gsap } from 'gsap';
import AppButton from '../../Components/AppButton.vue';
import AppCard from '../../Components/AppCard.vue';
import AppBadge from '../../Components/AppBadge.vue';
import AppIcon from '../../Components/AppIcon.vue';
import AppHeaderActions from '../../Components/AppHeaderActions.vue';
import AppAccordion from '../../Components/AppAccordion.vue';
import AppRadioGroup from '../../Components/AppRadioGroup.vue';
import AppInput from '../../Components/AppInput.vue';
import AppCurrencyInput from '../../Components/AppCurrencyInput.vue';
import { useMoney } from '../../composables/useMoney.js';
import AppWindow from './Parts/AppWindow.vue';
import ShotPipeline from './Parts/ShotPipeline.vue';
import ShotArrears from './Parts/ShotArrears.vue';
import ShotReports from './Parts/ShotReports.vue';

/* ==========================================================================
   SIDBM NEXT — STOREFRONT publik (struktur storefront bisnis normal)
   Alur: navbar · hero · untuk siapa · masalah-solusi · 3 baris fitur ·
   simulasi · daftar fitur tambahan · 3 langkah · harga · FAQ · CTA · footer
   ========================================================================== */

const { money } = useMoney();

// ── Navigasi ───────────────────────────────────────────────────────────────
const navLinks = [
    { label: 'Alur DBM', anchor: 'alur-dbm' },
    { label: 'Simulasi', anchor: 'simulasi' },
    { label: 'Fitur', anchor: 'fitur' },
    { label: 'Harga', anchor: 'harga' },
    { label: 'Tanya Jawab', anchor: 'faq' },
];
const mobileOpen = ref(false);

function scrollTo(anchor) {
    mobileOpen.value = false;
    if (typeof document === 'undefined') {
        return;
    }
    document.getElementById(anchor)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

const headerActions = computed(() => [
    {
        key: 'login',
        label: 'Mulai sekarang',
        icon: 'login',
        variant: 'primary',
        size: 'compact',
        href: '/login',
        class: 'hidden sm:inline-flex',
    },
    {
        key: 'menu',
        label: mobileOpen.value ? 'Tutup menu navigasi' : 'Buka menu navigasi',
        icon: mobileOpen.value ? 'close' : 'menu',
        iconOnly: true,
        onSelect: () => { mobileOpen.value = !mobileOpen.value; },
        class: 'lg:hidden',
    },
]);

// ── Untuk siapa ────────────────────────────────────────────────────────────
const audiences = [
    { icon: 'diversity_3', label: 'Pengelola BUMDesma LKD' },
    { icon: 'payments', label: 'Bendahara' },
    { icon: 'gavel', label: 'Kepala desa / Camat' },
    { icon: 'visibility', label: 'Pengawas kabupaten' },
];

// ── Masalah dan solusi ───────────────────────────────────────────────────────
const problems = [
    'Rekap setoran disusun manual untuk setiap kelompok.',
    'Kolektibilitas dan CKPN dihitung tangan tiap bulan.',
    'Koreksi salah catat dilakukan dengan hapus atau ubah angka.',
    'Laporan LPJ disusun ulang setiap akhir tahun.',
];
const solutions = [
    'Setoran tercatat per kelompok dan langsung masuk buku besar.',
    'Kolektibilitas 1–4 dan CKPN dihitung otomatis dari umur tunggakan.',
    'Koreksi lewat jurnal pembalik atomik — tanpa menghapus catatan asli.',
    'LPJ Pack satu berkas tahunan dihasilkan dari data yang sudah ada.',
];

// ── Fitur utama — 3 baris selang-seling ────────────────────────────────────
const features = [
    {
        id: 'pinjaman',
        shot: 'pipeline',
        title: 'Pinjaman dari pengajuan sampai lunas',
        body: 'Pengajuan kelompok masuk ke simulasi metode flat, lanjut verifikasi lapangan, sidang MAD, dan pencairan bertahap. Setiap angsuran otomatis terpecah menjadi pokok dan jasa, jadi saldo selalu akurat tanpa dihitung ulang.',
        points: ['Simulasi angsuran metode flat', 'Persetujuan lewat sidang MAD', 'Pokok dan jasa terpisah otomatis'],
    },
    {
        id: 'tunggakan',
        shot: 'arrears',
        title: 'Tunggakan terkendali',
        body: 'Umur tunggakan menentukan kolektibilitas 1 sampai 4 secara otomatis, sekaligus memicu surat peringatan SP1–SP3. CKPN mengikuti hasil penilaian, dan restrukturisasi maupun hapus buku tercatat rapi.',
        points: ['Kolektibilitas 1–4 otomatis', 'Surat peringatan SP1–SP3', 'CKPN dan hapus buku terjaga'],
    },
    {
        id: 'laporan',
        shot: 'reports',
        title: 'Laporan siap serah',
        body: 'Tersedia 17 format laporan baku sesuai SAK EP — dari LPP, aging pinjaman, neraca, laba rugi, arus kas, hingga CALK dan buku besar. Di akhir tahun, seluruh berkas digabung menjadi LPJ tahunan siap sidang MAD.',
        points: ['17 format laporan baku', 'Neraca dan laba rugi SAK EP', 'LPJ Pack satu berkas tahunan'],
    },
];

// ── Simulasi angsuran — rumus identik LoanSimulationService::calculateFlat ──
const pokok = ref(10000000);
const jasaPersen = ref(1.5);
const tenor = ref(12);

const tenorOptions = [
    { value: 6, label: '6 bulan' },
    { value: 12, label: '12 bulan' },
    { value: 18, label: '18 bulan' },
    { value: 24, label: '24 bulan' },
];

const sim = computed(() => {
    const principal = Math.max(0, Number(pokok.value) || 0);
    const months = Math.max(1, Number(tenor.value) || 1);
    const rate = Math.max(0, Number(jasaPersen.value) || 0);

    const totalJasa = principal * (rate / 100) * months;
    const pokokPerBulan = principal / months;
    const jasaPerBulan = totalJasa / months;
    const angsuran = pokokPerBulan + jasaPerBulan;

    return {
        angsuran: Math.round(angsuran),
        pokokPerBulan: Math.round(pokokPerBulan),
        jasaPerBulan: Math.round(jasaPerBulan),
        totalJasa: Math.round(totalJasa),
        totalKembali: Math.round(principal + totalJasa),
    };
});

// ── Fitur tambahan — daftar 2 kolom polos ──────────────────────────────────
const extras = [
    { icon: 'chat', title: 'Kuitansi WhatsApp', body: 'Kuitansi terkirim ke ketua kelompok begitu setoran tercatat.' },
    { icon: 'history', title: 'Koreksi jurnal pembalik', body: 'Salah catat diperbaiki dengan jurnal pembalik, bukan hapus.' },
    { icon: 'account_tree', title: 'COA SAK EP', body: 'Bagan akun mengikuti SAK EP dan terkunci agar konsisten.' },
    { icon: 'savings', title: 'RAPB', body: 'Rencana anggaran pendapatan dan belanja tersusun per periode.' },
    { icon: 'real_estate_agent', title: 'Aset & penyusutan', body: 'Aset tetap tercatat dengan penyusutan otomatis.' },
    { icon: 'smart_toy', title: 'Ariel asisten AI', body: 'Asisten keuangan menjawab dari regulasi di dalam aplikasi.' },
    { icon: 'groups', title: 'Portal anggota & pengawas', body: 'Anggota, pengawas kabupaten, dan provinsi punya portal sendiri.' },
    { icon: 'cloud_sync', title: 'Offline + migrasi data lama', body: 'Tetap jalan tanpa jaringan dan memindahkan data SIDBM lama.' },
];

// ── Cara kerja — 3 langkah ─────────────────────────────────────────────────
const steps = [
    { no: '1', title: 'Migrasi / siapkan data', body: 'Pindahkan data SIDBM lama tanpa kehilangan catatan, lalu siapkan akun dan COA.' },
    { no: '2', title: 'Catat pinjaman & angsuran harian', body: 'Petugas mencatat pengajuan, pencairan, dan setoran harian dari kasir.' },
    { no: '3', title: 'Cetak laporan & LPJ', body: 'Tarik laporan SAK EP dan LPJ Pack satu berkas saat dibutuhkan.' },
];

// ── Harga — BRIEF-f17-w4a: entitas PLAN dihapus; tanpa angka paket tetap.
const priceFeatures = [
    'Alur pinjaman dari pengajuan sampai lunas',
    'Kolektibilitas otomatis dan SP1–SP3',
    'Kuitansi WhatsApp dan koreksi jurnal pembalik',
    'COA SAK EP, RAPB, aset dan penyusutan',
    '17 format laporan dan LPJ Pack tahunan',
    'Ariel asisten AI, portal anggota dan pengawas',
    'Mode offline dan migrasi data lama',
];

// ── FAQ ────────────────────────────────────────────────────────────────────
const faqs = [
    {
        key: 'apa',
        title: 'Apa itu SIDBM Next?',
        content: 'SIDBM Next adalah aplikasi operasional dan akuntansi untuk BUMDesma LKD (Lembaga Keuangan Desa) dalam mengelola Dana Bergulir Masyarakat (DBM). Alurnya mencakup pengajuan pinjaman kelompok (SPP/UEP), verifikasi, sidang MAD, pencairan, angsuran harian, penanganan tunggakan, hingga laporan keuangan standar SAK EP.',
    },
    {
        key: 'angsuran',
        title: 'Bagaimana angsuran pokok dan jasa dihitung?',
        content: 'Sistem memakai metode flat: jasa dihitung dari plafon awal dan dibagi rata setiap periode. Pemisahan pokok dan jasa pada setiap angsuran mengikuti perhitungan yang sama dengan mesin di dalam aplikasi.',
    },
    {
        key: 'tunggakan',
        title: 'Bagaimana tunggakan dan CKPN ditangani?',
        content: 'Umur tunggakan otomatis menentukan kolektibilitas 1 sampai 4, yang kemudian memicu surat peringatan SP1–SP3 dan penyisihan CKPN. Restrukturisasi dan hapus buku terhadap CKPN juga tercatat.',
    },
    {
        key: 'laporan',
        title: 'Laporan apa saja yang tersedia?',
        content: 'Ada 17 format laporan baku, termasuk LPP, daftar tunggakan per umur, neraca SAK EP, laba rugi, arus kas, perubahan ekuitas, CALK, dan buku besar. Di akhir tahun, semua laporan bisa digabung menjadi LPJ Pack.',
    },
    {
        key: 'offline',
        title: 'Apakah tetap bisa dipakai saat jaringan terputus?',
        content: 'Ya. Pencatatan tetap berjalan dalam mode offline, lalu data disinkronkan saat koneksi pulih. Tersedia pula mesin migrasi untuk memindahkan data dari SIDBM lama tanpa kehilangan catatan.',
    },
    {
        key: 'pengawas',
        title: 'Apakah pengawas bisa melihat data kabupaten atau provinsi?',
        content: 'Pengawas kabupaten dan provinsi punya portal tersendiri untuk memantau konsolidasi. Anggota juga dapat mengakses portal anggota untuk melihat data pinjamannya.',
    },
];

const year = new Date().getFullYear();

/* ==========================================================================
   GSAP — animasi premium dengan penjaga prefers-reduced-motion.
   Semua elemen tetap terlihat tanpa JS (animasi hanya dari state gsap.from,
   bukan opacity-0 di CSS), sehingga konten tak pernah tersembunyi.
   ========================================================================== */
const heroRef = ref(null);
const simValueRef = ref(null);
const audienceStripRef = ref(null);
let ctx = null;
let seenSimValue = null;

function prefersReducedMotion() {
    return typeof window !== 'undefined'
        && typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

const cleanups = [];

function setupGsap() {
    if (typeof window === 'undefined' || prefersReducedMotion()) {
        return;
    }

    ctx = gsap.context(() => {
        // (1) Entrance stagger halus untuk section utama saat masuk viewport.
        const sections = gsap.utils.toArray('[data-anim="section"]');
        if (sections.length) {
            const io = new IntersectionObserver((entries) => {
                entries.forEach((entry) => {
                    if (!entry.isIntersecting) {
                        return;
                    }
                    gsap.from(entry.target, {
                        autoAlpha: 0,
                        y: 22,
                        duration: 0.55,
                        ease: 'power2.out',
                        clearProps: 'all',
                        onComplete() {
                            entry.target.removeAttribute('style');
                        },
                    });
                    io.unobserve(entry.target);
                });
            }, { threshold: 0.12 });
            sections.forEach((section) => io.observe(section));
            cleanups.push(() => io.disconnect());
        }

        // (2) Hero showcase berlapis: mock window + kartu mengambang masuk
        //     berurutan (stagger lembut) dengan autoAlpha reveal, lalu micro-float
        //     halus sekali pada mock window. Semua state bersih setelah selesai.
        if (heroRef.value) {
            const heroFloats = document.querySelectorAll('[data-anim="hero-float"]');
            const heroPill = document.querySelectorAll('[data-anim="hero-pill"]');

            const tl = gsap.timeline({ delay: 0.1 });

            if (heroPill.length) {
                tl.from(heroPill, {
                    autoAlpha: 0,
                    y: -8,
                    duration: 0.45,
                    ease: 'power2.out',
                    clearProps: 'all',
                });
            }

            tl.from(heroRef.value, {
                autoAlpha: 0,
                y: 26,
                duration: 0.6,
                ease: 'power2.out',
                clearProps: 'all',
            });

            if (heroFloats.length) {
                tl.from(heroFloats, {
                    autoAlpha: 0,
                    scale: 0.92,
                    y: 10,
                    duration: 0.45,
                    ease: 'back.out(1.4)',
                    stagger: 0.12,
                    clearProps: 'all',
                    onComplete() {
                        heroFloats.forEach((el) => el.removeAttribute('style'));
                    },
                }, '-=0.2');
            }

            tl.to({}, {
                duration: 0,
                onComplete() {
                    heroRef.value?.removeAttribute('style');
                    // Micro-float lembut sekali setelah reveal.
                    gsap.fromTo(
                        heroRef.value,
                        { y: -6 },
                        {
                            y: 0,
                            duration: 1.1,
                            ease: 'sine.inOut',
                            clearProps: 'all',
                            onComplete() {
                                heroRef.value?.removeAttribute('style');
                            },
                        },
                    );
                },
            });
        }

        // (4) Strip peran: stagger masuk chip.
        if (audienceStripRef.value) {
            const chips = audienceStripRef.value.querySelectorAll('[data-anim="chip"]');
            gsap.from(chips, {
                autoAlpha: 0,
                x: -10,
                duration: 0.4,
                ease: 'power2.out',
                stagger: 0.06,
                delay: 0.1,
                clearProps: 'all',
                onComplete() {
                    chips.forEach((chip) => chip.removeAttribute('style'));
                },
            });
        }
    });
}

// (3) Angka simulator: crossfade singkat saat hasil berubah.
watch(() => sim.value.angsuran, (next) => {
    if (typeof window === 'undefined' || prefersReducedMotion() || !simValueRef.value) {
        return;
    }
    if (seenSimValue === null) {
        seenSimValue = next;
        return;
    }
    seenSimValue = next;
    gsap.fromTo(
        simValueRef.value,
        { autoAlpha: 0.25, y: 6 },
        {
            autoAlpha: 1,
            y: 0,
            duration: 0.28,
            ease: 'power2.out',
            clearProps: 'all',
            onComplete() {
                simValueRef.value?.removeAttribute('style');
            },
        },
    );
});

function stripEmptyStyles() {
    if (typeof document === 'undefined') {
        return;
    }
    document.querySelectorAll('[style=""]').forEach((el) => el.removeAttribute('style'));
}

let styleObserver = null;

onMounted(() => {
    setupGsap();
    seenSimValue = sim.value.angsuran;
    // GSAP menulis atribut style inline; setelah animasi perlu dibersihkan agar
    // markup kembali bersih (style=0). Observer menangkap sisa atribut kosong.
    if (typeof window !== 'undefined') {
        window.setTimeout(stripEmptyStyles, 700);
        window.setTimeout(stripEmptyStyles, 1600);
        if (typeof MutationObserver !== 'undefined') {
            styleObserver = new MutationObserver(stripEmptyStyles);
            styleObserver.observe(document.body, { attributes: true, attributeFilter: ['style'], subtree: true });
        }
    }
});

onBeforeUnmount(() => {
    cleanups.forEach((fn) => fn());
    cleanups.length = 0;
    if (styleObserver) {
        styleObserver.disconnect();
        styleObserver = null;
    }
    if (ctx) {
        ctx.revert();
        ctx = null;
    }
});
</script>

<template>
    <div class="min-h-screen bg-surface font-sans text-on-surface">
        <Head title="SIDBM Next — Sistem Informasi Akuntansi & Operasional BUMDesma LKD">
            <meta
                name="description"
                content="SIDBM Next: sistem informasi pengelolaan Dana Bergulir Masyarakat (DBM) dan akuntansi SAK EP untuk BUMDesma LKD — dari pengajuan pinjaman sampai LPJ Pack."
            />
        </Head>

        <!-- 1 · NAVBAR -->
        <header class="sticky top-0 z-40 border-b border-outline-variant bg-surface-container-lowest">
            <div class="mx-auto flex h-16 max-w-7xl items-center justify-between gap-4 px-4 sm:px-6 lg:px-8">
                <Link href="/" class="flex items-center gap-2.5" aria-label="SIDBM Next — beranda">
                    <span class="grid size-9 place-items-center rounded-lg bg-primary text-on-primary">
                        <AppIcon name="account_balance" class="text-xl" />
                    </span>
                    <span class="text-lg font-medium tracking-tight text-primary">SIDBM Next</span>
                </Link>

                <nav class="hidden items-center gap-1 lg:flex" aria-label="Navigasi utama">
                    <a
                        v-for="link in navLinks"
                        :key="link.anchor"
                        :href="`#${link.anchor}`"
                        class="rounded-lg px-3 py-2 text-sm font-medium text-primary transition-colors hover:bg-surface-container-low"
                        @click="scrollTo(link.anchor)"
                    >
                        {{ link.label }}
                    </a>
                </nav>

                <div class="flex items-center gap-2">
                    <Link :href="route('login')" class="hidden text-sm font-medium text-primary hover:text-primary-container sm:inline-flex sm:items-center sm:px-3 sm:py-2.5">
                        Masuk
                    </Link>
                    <AppHeaderActions :items="headerActions" />
                </div>
            </div>

            <div v-if="mobileOpen" class="border-t border-outline-variant bg-surface-container-lowest lg:hidden">
                <div class="mx-auto max-w-7xl space-y-1 px-4 py-3 sm:px-6">
                    <a
                        v-for="link in navLinks"
                        :key="`m-${link.anchor}`"
                        :href="`#${link.anchor}`"
                        class="block rounded-lg px-3 py-2 text-sm font-medium text-primary transition-colors hover:bg-surface-container-low"
                        @click="scrollTo(link.anchor)"
                    >
                        {{ link.label }}
                    </a>
                    <Link :href="route('login')" class="block pt-1 sm:hidden">
                        <AppButton variant="primary" class="w-full" icon="login">Mulai sekarang</AppButton>
                    </Link>
                </div>
            </div>
        </header>

        <main>
            <!-- 2 · HERO -->
            <section class="relative overflow-hidden border-b border-outline-variant bg-gradient-to-b from-surface via-surface-container-low/40 to-surface-container-lowest">
                <!-- Aksen geometris tipis di layer belakang: tersembunyi di mobile, rapi di desktop -->
                <div class="pointer-events-none absolute inset-x-0 top-0 hidden h-full lg:block" aria-hidden="true">
                    <div class="mx-auto grid h-full max-w-7xl grid-cols-2 px-4 sm:px-6 lg:px-8">
                        <div class="border-l border-outline-variant/30"></div>
                        <div class="border-l border-r border-outline-variant/30"></div>
                    </div>
                </div>
                <div class="pointer-events-none absolute -top-24 -right-24 hidden size-72 rotate-45 rounded-[3rem] border border-outline-variant/40 bg-primary/[0.03] lg:block" aria-hidden="true"></div>
                <div class="pointer-events-none absolute bottom-0 left-1/3 hidden font-mono text-[10px] tracking-[0.4em] text-outline-variant/60 lg:block" aria-hidden="true">SIDBM · CIVIC LEDGER</div>

                <div class="relative mx-auto grid max-w-7xl grid-cols-1 items-center gap-12 px-4 py-14 sm:px-6 lg:min-h-[calc(100vh-4rem)] lg:grid-cols-2 lg:gap-14 lg:py-16 lg:px-8">
                    <!-- KOLOM KIRI -->
                    <div>
                        <!-- Pill status hidup -->
                        <span
                            class="mb-6 inline-flex items-center gap-2 rounded-full border border-outline-variant bg-surface-container-lowest/80 px-3 py-1.5 text-xs font-medium text-on-surface-variant backdrop-blur-sm"
                            data-anim="hero-pill"
                        >
                            <span class="relative flex size-2" aria-hidden="true">
                                <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-secondary opacity-75"></span>
                                <span class="relative inline-flex size-2 rounded-full bg-secondary"></span>
                            </span>
                            BUMDesma LKD Pengelola DBM &bull; Sesuai Regulasi Kemendesa
                        </span>

                        <h1 class="text-4xl font-medium leading-[1.1] tracking-tight sm:text-5xl lg:text-[3.25rem]">
                            <span class="text-on-surface">Tata Kelola DBM BUMDesma LKD, </span>
                            <span class="relative inline-block text-primary">
                                patuh regulasi &amp; standar akuntansi
                                <span class="absolute -bottom-1 left-0 h-1 w-full rounded-full bg-tertiary-fixed-dim/70" aria-hidden="true"></span>
                            </span><span class="text-primary">.</span>
                        </h1>

                        <p class="mt-6 max-w-xl text-lg leading-relaxed text-on-surface-variant">
                            Sistem operasional dan pembukuan resmi BUMDesma LKD pengelola Dana Bergulir Masyarakat. Otomatisasi pinjaman kelompok, kolektibilitas SP1&ndash;SP3, hingga laporan keuangan standar SAK Entitas Privat (SAK EP) siap sidang Musyawarah Antar Desa (MAD).
                        </p>

                        <div class="mt-8 flex flex-wrap items-center gap-3">
                            <Link :href="route('login')">
                                <AppButton variant="primary" size="large" icon="login">Mulai sekarang</AppButton>
                            </Link>
                            <AppButton variant="secondary" size="large" icon="south" @click="scrollTo('alur-dbm')">
                                Lihat alur DBM
                            </AppButton>
                        </div>

                        <!-- Trust indicators bar -->
                        <div class="mt-8 flex flex-wrap items-center gap-x-7 gap-y-4 border-t border-outline-variant/60 pt-6">
                            <div class="flex items-center gap-2">
                                <AppIcon name="verified" class="text-base text-secondary" />
                                <span class="text-sm font-medium text-secondary">SAK EP Compliant</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <AppIcon name="gavel" class="text-base text-primary" />
                                <span class="text-sm font-medium text-primary">Amanat Regulasi</span>
                            </div>
                            <div class="flex items-center gap-2">
                                <AppIcon name="assessment" class="text-base text-tertiary" />
                                <span class="text-sm font-medium text-tertiary">LPJ Siap Sidang MAD</span>
                            </div>
                        </div>
                    </div>

                    <!-- KOLOM KANAN: panggung showcase berlapis -->
                    <div class="relative min-w-0">
                        <div ref="heroRef">
                            <AppWindow
                                title="SIDBM Next"
                                context="tabs"
                                class="shadow-2xl shadow-primary/5 border border-outline-variant/80 rounded-xl overflow-hidden"
                            >
                                <!-- Top metrics mini-grid -->
                                <div class="grid grid-cols-3 gap-2">
                                    <div class="rounded-lg border border-outline-variant bg-surface-container-lowest p-2.5">
                                        <p class="text-[10px] leading-tight text-on-surface-variant">Plafon Bergulir Aktif</p>
                                        <p class="mt-1 font-mono text-xs font-medium tabular-nums text-on-surface">Rp 1.480.000.000</p>
                                    </div>
                                    <div class="rounded-lg border border-outline-variant bg-surface-container-lowest p-2.5">
                                        <p class="text-[10px] leading-tight text-on-surface-variant">Kelancaran Angsuran</p>
                                        <p class="mt-1 font-mono text-xs font-medium tabular-nums text-secondary">98.6%</p>
                                    </div>
                                    <div class="rounded-lg border border-outline-variant bg-surface-container-lowest p-2.5">
                                        <p class="text-[10px] leading-tight text-on-surface-variant">NPL Terkendali</p>
                                        <p class="mt-1 text-xs font-medium text-on-surface-variant">1.4%</p>
                                    </div>
                                </div>

                                <!-- Alur pinjaman aktif (stage tracker) -->
                                <div class="mt-4 rounded-lg border border-outline-variant bg-surface-container-lowest p-3">
                                    <p class="mb-3 text-xs font-medium text-primary">Alur pinjaman aktif</p>
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-2 text-xs">
                                        <span class="inline-flex items-center gap-1 font-medium text-on-surface-variant">
                                            <AppIcon name="check_circle" class="text-sm text-secondary" />Pengajuan
                                        </span>
                                        <AppIcon name="chevron_right" class="text-sm text-outline" />
                                        <span class="inline-flex items-center gap-1 font-medium text-on-surface-variant">
                                            <AppIcon name="check_circle" class="text-sm text-secondary" />Verifikasi
                                        </span>
                                        <AppIcon name="chevron_right" class="text-sm text-outline" />
                                        <AppBadge tone="warning-soft">Sidang MAD (Aktif)</AppBadge>
                                        <AppIcon name="chevron_right" class="text-sm text-outline" />
                                        <span class="font-medium text-on-surface-variant">Pencairan</span>
                                    </div>
                                </div>

                                <!-- Riwayat transaksi terverifikasi -->
                                <div class="mt-4 rounded-lg border border-outline-variant bg-surface-container-lowest p-3">
                                    <p class="mb-2 text-xs font-medium text-primary">Riwayat transaksi terverifikasi</p>
                                    <div class="space-y-2">
                                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-outline-variant py-2 first:border-t-0 first:pt-0">
                                            <div class="min-w-0">
                                                <p class="font-mono text-xs font-medium tabular-nums text-on-surface">SPK-2025-0142</p>
                                                <p class="text-[11px] text-on-surface-variant">Kelompok Melati III</p>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                <span class="font-mono text-xs font-medium tabular-nums text-on-surface">Rp 48.000.000</span>
                                                <AppBadge tone="primary-soft">Sidang MAD Disetujui</AppBadge>
                                            </div>
                                        </div>
                                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-outline-variant py-2">
                                            <div class="min-w-0">
                                                <p class="text-xs font-medium text-on-surface">Kasir Masuk</p>
                                                <p class="text-[11px] text-on-surface-variant">Kelompok Mawar IV</p>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                <span class="font-mono text-xs font-medium tabular-nums text-on-surface">Rp 983.333</span>
                                                <AppBadge tone="success-soft">Kuitansi WA Terkirim</AppBadge>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </AppWindow>
                        </div>

                        <!-- Kartu mengambang: atas kanan -->
                        <AppCard
                            data-anim="hero-float"
                            :padded="false"
                            bordered
                            class="absolute -top-4 -right-4 z-20 hidden items-center gap-3 rounded-xl border-outline-variant bg-surface-container-lowest p-3 shadow-xl sm:flex"
                        >
                            <AppIcon name="verified" tone="secondary" :containerSize="9" containerShape="rounded" />
                            <div class="min-w-0">
                                <p class="text-xs font-medium text-on-surface">Sidang MAD Disetujui</p>
                                <p class="text-[11px] text-on-surface-variant">Plafon Rp 50.000.000</p>
                            </div>
                        </AppCard>

                        <!-- Kartu mengambang: bawah kiri -->
                        <AppCard
                            data-anim="hero-float"
                            :padded="false"
                            bordered
                            class="absolute -bottom-4 -left-4 z-20 hidden items-center gap-3 rounded-xl border-outline-variant bg-surface-container-lowest p-3 shadow-xl sm:flex"
                        >
                            <AppIcon name="receipt_long" tone="primary" :containerSize="9" containerShape="rounded" />
                            <div class="min-w-0">
                                <p class="text-xs font-medium text-on-surface">Setoran Kas Masuk</p>
                                <p class="font-mono text-[11px] tabular-nums text-on-surface-variant">Rp 12.500.000</p>
                            </div>
                        </AppCard>
                    </div>
                </div>
            </section>

            <!-- 3 · UNTUK SIAPA — pita peran -->
            <section data-anim="section" class="border-b border-outline-variant bg-primary-container">
                <div
                    ref="audienceStripRef"
                    class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-x-8 gap-y-4 px-4 py-5 text-on-primary-container sm:px-6 lg:px-8"
                >
                    <span class="text-sm font-medium tracking-wide text-on-primary-container">Untuk siapa</span>
                    <ul class="flex flex-wrap items-center gap-2 sm:gap-3">
                        <li
                            v-for="audience in audiences"
                            :key="audience.label"
                            data-anim="chip"
                            class="flex items-center gap-2.5 rounded-full border border-on-primary-container/20 bg-on-primary-container/5 px-3 py-1.5 transition-colors hover:bg-primary/10"
                        >
                            <span class="grid size-7 shrink-0 place-items-center rounded-full bg-on-primary-container/12">
                                <AppIcon :name="audience.icon" class="text-base text-on-primary-container" />
                            </span>
                            <span class="text-sm font-medium text-on-primary-container">{{ audience.label }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- 4 · MASALAH DAN SOLUSI -->
            <section data-anim="section" class="border-b border-outline-variant bg-surface-container-low">
                <div class="mx-auto grid max-w-7xl grid-cols-1 px-4 py-14 sm:px-6 lg:grid-cols-2 lg:px-8">
                    <div class="lg:pr-10">
                        <h2 class="text-xl font-medium text-on-surface">Yang biasanya terjadi</h2>
                        <ul class="mt-5 space-y-1">
                            <li v-for="item in problems" :key="item" class="flex items-start gap-3 rounded-lg px-2 py-2 transition-colors hover:bg-surface-container">
                                <AppIcon name="close" class="mt-0.5 text-lg text-outline" />
                                <span class="text-base leading-relaxed text-on-surface-variant">{{ item }}</span>
                            </li>
                        </ul>
                    </div>

                    <div class="mt-10 border-outline-variant lg:mt-0 lg:border-l lg:pl-10">
                        <h2 class="text-xl font-medium text-primary">Dengan SIDBM Next</h2>
                        <ul class="mt-5 space-y-1">
                            <li v-for="item in solutions" :key="item" class="flex items-start gap-3 rounded-lg px-2 py-2 transition-colors hover:bg-surface-container">
                                <AppIcon name="check" class="mt-0.5 text-lg text-secondary" />
                                <span class="text-base leading-relaxed text-on-surface">{{ item }}</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- 5 · FITUR UTAMA — 3 baris selang-seling -->
            <section data-anim="section" id="alur-dbm" class="border-b border-outline-variant bg-surface-container-lowest">
                <div class="mx-auto max-w-7xl space-y-16 px-4 py-20 sm:px-6 lg:space-y-20 lg:px-8 lg:py-28">
                    <article
                        v-for="(feature, index) in features"
                        :key="feature.id"
                        class="grid grid-cols-1 items-center gap-8 lg:grid-cols-2 lg:gap-14"
                    >
                        <div :class="index % 2 === 1 ? 'lg:order-2' : ''">
                            <h3 class="text-3xl font-medium leading-snug tracking-tight text-primary lg:text-4xl">{{ feature.title }}</h3>
                            <p class="mt-4 text-lg leading-relaxed text-on-surface-variant">{{ feature.body }}</p>
                            <ul class="mt-6 space-y-1">
                                <li v-for="point in feature.points" :key="point" class="flex items-center gap-2 rounded-lg px-2 py-1.5 text-base text-on-surface transition-colors hover:bg-surface-container-low">
                                    <AppIcon name="check" class="text-lg text-secondary" />
                                    {{ point }}
                                </li>
                            </ul>
                        </div>
                        <div class="min-w-0" :class="index % 2 === 1 ? 'lg:order-1' : ''">
                            <ShotPipeline v-if="feature.shot === 'pipeline'" />
                            <ShotArrears v-else-if="feature.shot === 'arrears'" />
                            <ShotReports v-else />
                        </div>
                    </article>
                </div>
            </section>

            <!-- 6 · SIMULASI ANGSURAN — band bertona (act) -->
            <section data-anim="section" id="simulasi" class="border-b border-outline-variant bg-primary-container">
                <div class="mx-auto max-w-[64rem] px-4 py-20 text-on-primary-container sm:px-6 lg:px-8 lg:py-28">
                    <h2 class="text-3xl font-medium tracking-tight text-on-primary lg:text-4xl">Simulasi angsuran</h2>
                    <span class="mt-4 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <p class="mt-4 text-lg leading-relaxed text-on-primary">
                        Hitung angsuran metode flat untuk melihat gambaran sebelum mengajukan.
                    </p>

                    <AppCard :padded="false" class="mt-8 overflow-hidden">
                        <div class="grid grid-cols-1 lg:grid-cols-2">
                            <div class="p-6 sm:p-8">
                                <p class="text-sm font-medium text-primary">Parameter pinjaman</p>

                                <div class="mt-6 grid grid-cols-1 gap-6">
                                    <!-- Jumlah pinjaman — komponen katalog AppCurrencyInput -->
                                    <AppCurrencyInput v-model="pokok" label="Jumlah pinjaman" icon="payments" :step="1000000" :max="500000000" />

                                    <!-- Tenor — komponen katalog AppRadioGroup (lebar penuh = input) -->
                                    <AppRadioGroup v-model="tenor" label="Tenor" :options="tenorOptions" />

                                    <!-- Jasa per bulan — komponen katalog AppInput -->
                                    <AppInput
                                        v-model="jasaPersen"
                                        label="Jasa per bulan (%)"
                                        icon="percent"
                                        type="number"
                                        step="0.1"
                                        hint="Jasa dihitung dari plafon awal (metode flat)."
                                    />
                                </div>
                            </div>

                            <div class="border-t border-outline-variant bg-surface-container-low p-6 sm:p-8 lg:border-l lg:border-t-0">
                                <p class="text-sm font-medium text-on-surface-variant">Angsuran per bulan</p>
                                <p ref="simValueRef" class="mt-1 text-4xl font-medium leading-tight tabular-nums tracking-tight text-primary sm:text-5xl">
                                    {{ money(sim.angsuran) }}
                                </p>

                                <dl class="mt-6 space-y-2.5 border-t border-outline-variant pt-5 text-sm">
                                    <div class="flex items-center justify-between gap-4">
                                        <dt class="text-on-surface-variant">Pokok per bulan</dt>
                                        <dd class="font-medium tabular-nums text-on-surface">{{ money(sim.pokokPerBulan) }}</dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-4">
                                        <dt class="text-on-surface-variant">Jasa per bulan</dt>
                                        <dd class="font-medium tabular-nums text-on-surface">{{ money(sim.jasaPerBulan) }}</dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-4">
                                        <dt class="text-on-surface-variant">Total jasa</dt>
                                        <dd class="font-medium tabular-nums text-on-surface">{{ money(sim.totalJasa) }}</dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-4 border-t border-outline-variant pt-2.5">
                                        <dt class="text-on-surface-variant">Total kembali</dt>
                                        <dd class="font-medium tabular-nums text-primary">{{ money(sim.totalKembali) }}</dd>
                                    </div>
                                </dl>

                                <p class="mt-5 flex items-start gap-2 text-xs leading-relaxed text-on-surface-variant">
                                    <AppIcon name="info" class="text-base text-outline" />
                                    Simulasi memakai metode flat — sama dengan mesin hitung di dalam aplikasi.
                                </p>
                            </div>
                        </div>
                    </AppCard>
                </div>
            </section>

            <!-- 7 · FITUR TAMBAHAN — daftar 2 kolom polos -->
            <section data-anim="section" id="fitur" class="border-b border-outline-variant bg-surface-container-lowest">
                <div class="mx-auto max-w-7xl px-4 py-14 sm:px-6 lg:px-8">
                    <h2 class="text-3xl font-medium tracking-tight text-primary lg:text-4xl">Yang juga ada di dalamnya</h2>
                    <span class="mt-4 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <p class="mt-4 text-lg leading-relaxed text-on-surface-variant">
                        Fitur pendukung yang menyertai alur utama, dari kuitansi sampai asisten keuangan.
                    </p>
                    <div class="mt-8 grid grid-cols-1 gap-x-12 gap-y-2 sm:grid-cols-2">
                        <div
                            v-for="extra in extras"
                            :key="extra.title"
                            class="flex items-start gap-3 rounded-lg p-2 transition-colors hover:bg-surface-container-low"
                        >
                            <AppIcon :name="extra.icon" class="mt-0.5 text-xl text-primary" />
                            <div>
                                <p class="text-base font-medium text-on-surface">{{ extra.title }}</p>
                                <p class="mt-1 text-sm leading-relaxed text-on-surface-variant">{{ extra.body }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- 8 · CARA KERJA — 3 langkah -->
            <section data-anim="section" id="cara-kerja" class="border-b border-outline-variant bg-surface-container">
                <div class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8 lg:py-28">
                    <h2 class="text-3xl font-medium tracking-tight text-primary lg:text-4xl">Cara mulai</h2>
                    <span class="mt-4 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <p class="mt-4 text-lg leading-relaxed text-on-surface-variant">
                        Tiga langkah dari data lama sampai laporan siap serah.
                    </p>
                    <ol class="mt-10 grid grid-cols-1 gap-8 sm:grid-cols-3">
                        <AppCard
                            as="li"
                            v-for="step in steps"
                            :key="step.no"
                            bordered
                            class="list-none h-full p-6 transition-colors hover:border-primary/40"
                        >
                            <span class="font-mono text-5xl font-medium tabular-nums text-tertiary-fixed-dim">{{ step.no }}</span>
                            <h3 class="mt-3 text-lg font-medium text-primary">{{ step.title }}</h3>
                            <p class="mt-2 text-base leading-relaxed text-on-surface-variant">{{ step.body }}</p>
                        </AppCard>
                    </ol>
                </div>
            </section>

            <!-- 9 · HARGA -->
            <section data-anim="section" id="harga" class="border-b border-outline-variant bg-surface-container-lowest">
                <div class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8 lg:py-28">
                    <h2 class="text-3xl font-medium tracking-tight text-primary lg:text-4xl">Harga</h2>
                    <span class="mt-4 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <p class="mt-4 text-lg leading-relaxed text-on-surface-variant">
                        Satu paket untuk seluruh fitur; harga per tenant, tagihan bulanan.
                    </p>

                    <div class="mx-auto mt-8 max-w-[30rem]">
                        <AppCard bordered class="relative overflow-hidden transition-colors hover:border-primary/60">
                            <span class="absolute inset-x-0 top-0 h-[3px] bg-tertiary-fixed-dim" aria-hidden="true" />
                            <p class="text-base font-medium text-on-surface">Paket SIDBM</p>

                            <p class="mt-3 text-2xl font-medium text-primary">
                                Hubungi kami untuk penawaran
                            </p>

                            <ul class="mt-6 space-y-2.5 border-t border-outline-variant pt-6">
                                <li v-for="item in priceFeatures" :key="item" class="flex items-start gap-2.5 text-sm text-on-surface">
                                    <AppIcon name="check" class="mt-0.5 text-lg text-secondary" />
                                    {{ item }}
                                </li>
                            </ul>

                            <Link :href="route('login')" class="mt-6 block">
                                <AppButton variant="primary" class="w-full" icon="login">Mulai sekarang</AppButton>
                            </Link>
                        </AppCard>
                    </div>
                </div>
            </section>

            <!-- 10 · FAQ -->
            <section data-anim="section" id="faq" class="border-b border-outline-variant bg-surface-container-low">
                <div class="mx-auto max-w-[48rem] px-4 py-20 sm:px-6 lg:px-8 lg:py-28">
                    <h2 class="text-3xl font-medium tracking-tight text-primary lg:text-4xl">Tanya jawab</h2>
                    <span class="mt-4 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <p class="mt-4 text-lg leading-relaxed text-on-surface-variant">
                        Pertanyaan yang paling sering muncul sebelum memulai.
                    </p>
                    <div class="mt-8">
                        <AppAccordion :items="faqs" />
                    </div>
                </div>
            </section>

            <!-- 11 · CTA PENUTUP -->
            <section class="bg-primary">
                <div class="mx-auto flex max-w-7xl flex-col items-start gap-6 px-4 py-16 sm:px-6 lg:flex-row lg:items-center lg:justify-between lg:px-8 lg:py-20">
                    <div class="max-w-2xl">
                        <span class="mb-4 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                        <p class="text-2xl font-medium leading-snug text-on-primary sm:text-3xl">
                            Mulai tertibkan dana bergulir dari pengajuan pertama Anda.
                        </p>
                    </div>
                    <Link :href="route('login')">
                        <AppButton variant="secondary" size="large" icon="login">Mulai sekarang</AppButton>
                    </Link>
                </div>
            </section>
        </main>

        <!-- 12 · FOOTER -->
        <footer class="bg-surface-container-lowest">
            <div class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8">
                <div class="grid grid-cols-1 gap-8 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="sm:col-span-2 lg:col-span-1">
                        <div class="flex items-center gap-2.5">
                            <span class="grid size-9 place-items-center rounded-lg bg-primary text-on-primary">
                                <AppIcon name="account_balance" class="text-xl" />
                            </span>
                            <span class="text-lg font-medium tracking-tight text-primary">SIDBM Next</span>
                        </div>
                        <p class="mt-4 max-w-sm text-sm leading-relaxed text-on-surface-variant">
                            Sistem informasi pengelolaan Dana Bergulir Masyarakat (DBM) dan akuntansi SAK EP untuk BUMDesma LKD.
                        </p>
                    </div>

                    <div>
                        <p class="text-sm font-medium text-primary">Produk</p>
                        <ul class="mt-3 space-y-2">
                            <li v-for="link in navLinks" :key="`f-${link.anchor}`">
                                <AppButton variant="ghost" size="compact" class="px-0" @click="scrollTo(link.anchor)">
                                    {{ link.label }}
                                </AppButton>
                            </li>
                        </ul>
                    </div>

                    <div>
                        <p class="text-sm font-medium text-primary">Masuk</p>
                        <ul class="mt-3 space-y-2">
                            <li>
                                <Link :href="route('login')" class="text-sm text-on-surface-variant transition-colors hover:text-primary">Masuk aplikasi</Link>
                            </li>
                            <li>
                                <Link :href="route('portal.index')" class="text-sm text-on-surface-variant transition-colors hover:text-primary">Portal anggota</Link>
                            </li>
                            <li>
                                <Link :href="route('regency.dashboard')" class="text-sm text-on-surface-variant transition-colors hover:text-primary">Portal pengawas kabupaten</Link>
                            </li>
                        </ul>
                    </div>

                    <div>
                        <p class="text-sm font-medium text-primary">Dasar hukum</p>
                        <ul class="mt-3 space-y-2 text-sm text-on-surface-variant">
                            <li>Sistem Informasi Bumdesma LKD sesuai PP No. 11/2021, Permendesa PDTT No. 15/2021 dan Kepmendesa PDTT No. 136/2022</li>
                        </ul>
                    </div>
                </div>

                <div class="mt-10 border-t border-outline-variant pt-6">
                    <p class="text-xs tabular-nums text-on-surface-variant">
                        © {{ year }} SIDBM Next.
                    </p>
                </div>
            </div>
        </footer>
    </div>
</template>
