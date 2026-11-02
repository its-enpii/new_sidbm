<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, onMounted, onUnmounted, nextTick } from 'vue';
import gsap from 'gsap';
import AppBadge from '../../Components/AppBadge.vue';
import AppButton from '../../Components/AppButton.vue';
import AppCheckbox from '../../Components/AppCheckbox.vue';
import AppIcon from '../../Components/AppIcon.vue';
import AppIconButton from '../../Components/AppIconButton.vue';
import AppInput from '../../Components/AppInput.vue';
import { useMoney } from '../../composables/useMoney.js';

const props = defineProps({
    // Present only when this browser session is already signed in as someone
    // else (another tab on the same host). Never take that session over silently.
    activeSession: { type: Object, default: null },
});

const { money } = useMoney();

/*
 * Identitas lembaga dari DB (share Inertia), bukan brand yang di-hardcode.
 * `next-app.sidbm.net` adalah host bersama multi-tenant: sebelum login belum
 * ada user sehingga TenantContext belum ter-init dan `organization`/`tenant`/
 * `logoPath` ABSENT. Saat itu UI memakai identitas netral + ikon netral, dan
 * TIDAK menebak tenant mana pun.
 */
const page = usePage();
// Nama lembaga: organization.name (host per-tenant) -> tenant.name.
const institutionName = computed(() => {
    const name = page.props.organization?.name ?? page.props.tenant?.name ?? '';
    return typeof name === 'string' && name.trim() !== '' ? name.trim() : null;
});
// Tanpa identitas tenant (host bersama pra-login) -> label netral.
const brandName = computed(() => institutionName.value ?? 'Portal BUMDesma');
const brandSubtitle = computed(() => {
    const location = [page.props.organization?.district_name, page.props.organization?.regency_name]
        .filter((part) => typeof part === 'string' && part.trim() !== '')
        .join(', ');

    return location || 'Sistem Keuangan BUMDesma';
});
// Logo hanya dari host per-tenant (`organization.logo_url`) atau `logoPath`;
// tanpa logo -> ikon netral, bukan logo template/dummy.
const brandLogo = computed(() => {
    const candidates = [page.props.organization?.logo_url, page.props.logoPath];
    for (const candidate of candidates) {
        if (typeof candidate === 'string' && candidate.trim() !== '') {
            return candidate;
        }
    }

    return null;
});
const documentTitle = computed(() => `Masuk · ${brandName.value}`);

const showPassword = ref(false);
const form = useForm({ identifier: '', password: '', remember: false, switch_user: false });
const formContainerRef = ref(null);
const leftPanelRef = ref(null);
const eyeButtonRef = ref(null);
const showcaseRef = ref(null);
const reduceMotion = ref(false);

function submit() {
    form.post('/login', {
        onFinish: () => form.reset('password'),
        onError: () => {
            if (reduceMotion.value || !formContainerRef.value) {
                return;
            }
            gsap.fromTo(
                formContainerRef.value,
                { x: -12 },
                {
                    x: 12,
                    duration: 0.07,
                    repeat: 5,
                    yoyo: true,
                    ease: 'sine.inOut',
                    onComplete: () => {
                        gsap.set(formContainerRef.value, { x: 0 });
                    },
                }
            );
        },
    });
}

function togglePasswordVisibility() {
    showPassword.value = !showPassword.value;
    if (eyeButtonRef.value && !reduceMotion.value) {
        gsap.fromTo(
            eyeButtonRef.value,
            { scale: 0.85, rotate: -12 },
            { scale: 1, rotate: 0, duration: 0.28, ease: 'back.out(2)' }
        );
    }
}

// Interactive parallax on left branding panel (subtle, token-driven).
function onPanelMouseMove(e) {
    if (reduceMotion.value || !leftPanelRef.value) {
        return;
    }
    const rect = leftPanelRef.value.getBoundingClientRect();
    const deltaX = (e.clientX - rect.left - rect.width / 2) / (rect.width / 2);
    const deltaY = (e.clientY - rect.top - rect.height / 2) / (rect.height / 2);

    gsap.to('.showcase-stack', {
        x: deltaX * 10,
        y: deltaY * 10,
        duration: 0.5,
        ease: 'power2.out',
    });
    gsap.to('.panel-rule-1', {
        x: deltaX * 18,
        y: deltaY * 18,
        duration: 0.6,
        ease: 'power2.out',
    });
    gsap.to('.panel-rule-2', {
        x: -deltaX * 14,
        y: -deltaY * 14,
        duration: 0.6,
        ease: 'power2.out',
    });
}

function onPanelMouseLeave() {
    if (reduceMotion.value) {
        return;
    }
    gsap.to('.showcase-stack, .panel-rule-1, .panel-rule-2', {
        x: 0,
        y: 0,
        duration: 0.8,
        ease: 'power3.out',
    });
}

onMounted(() => {
    reduceMotion.value =
        typeof window !== 'undefined' &&
        window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches === true;
    if (reduceMotion.value) {
        return;
    }

    nextTick(() => {
        // Left panel — quiet rule drift.
        gsap.to('.panel-rule-1', {
            y: -14,
            x: 8,
            duration: 7,
            repeat: -1,
            yoyo: true,
            ease: 'sine.inOut',
        });
        gsap.to('.panel-rule-2', {
            y: 16,
            x: -10,
            duration: 8,
            repeat: -1,
            yoyo: true,
            ease: 'sine.inOut',
            delay: 1,
        });

        // Left panel reveal — brand, summary card, copy, footer.
        const tl = gsap.timeline({ defaults: { ease: 'power3.out' } });
        tl.fromTo('.brand-header', { opacity: 0, y: -18 }, { opacity: 1, y: 0, duration: 0.55 })
            .fromTo(
                '.showcase-stack',
                { opacity: 0, y: 28 },
                { opacity: 1, y: 0, duration: 0.7 },
                '-=0.25'
            )
            .fromTo(
                '.summary-row',
                { opacity: 0, x: -12 },
                { opacity: 1, x: 0, duration: 0.5, stagger: 0.09 },
                '-=0.35'
            )
            .fromTo(
                '.brand-text',
                { opacity: 0, y: 22 },
                { opacity: 1, y: 0, duration: 0.65, stagger: 0.12 },
                '-=0.4'
            )
            .fromTo('.brand-footer', { opacity: 0 }, { opacity: 1, duration: 0.5 }, '-=0.25');

        // Right form — staggered entrance.
        gsap.fromTo(
            '.form-anim-item',
            { opacity: 0, y: 20 },
            { opacity: 1, y: 0, duration: 0.6, stagger: 0.075, ease: 'power2.out', delay: 0.08 }
        );
    });
});

onUnmounted(() => {
    gsap.killTweensOf('.showcase-stack, .panel-rule-1, .panel-rule-2, .form-anim-item');
});
</script>

<template>
    <Head :title="documentTitle" />

    <main class="flex min-h-screen overflow-hidden bg-surface font-sans text-on-surface">
        <!-- Left Branding Panel — Civic Ledger -->
        <section
            ref="leftPanelRef"
            class="relative hidden w-[52%] flex-col justify-between overflow-hidden bg-primary p-12 lg:flex select-none"
            :aria-label="`Informasi ${brandName}`"
            @mousemove="onPanelMouseMove"
            @mouseleave="onPanelMouseLeave"
        >
            <!-- Overlay pola garis tipis (token) -->
            <div class="pointer-events-none absolute inset-0 opacity-[0.14] panel-rule-1" aria-hidden="true">
                <div class="flex h-full w-full flex-col justify-between">
                    <span v-for="line in 9" :key="`h-${line}`" class="h-px w-full bg-on-primary/40" />
                </div>
            </div>
            <div class="pointer-events-none absolute inset-0 opacity-[0.10] panel-rule-2" aria-hidden="true">
                <div class="flex h-full w-full justify-between">
                    <span v-for="line in 7" :key="`v-${line}`" class="h-full w-px bg-on-primary/40" />
                </div>
            </div>

            <!-- Brand header -->
            <div class="brand-header relative z-10 flex items-center justify-between">
                <!-- Navbar kiri: logo + nama lembaga (dari DB) + lokasi -->
                <Link href="/" class="group flex min-w-0 items-center gap-3 transition hover:opacity-90">
                    <div class="grid size-12 shrink-0 place-items-center overflow-hidden rounded-xl border border-on-primary/20 bg-primary-container text-on-primary">
                        <img
                            v-if="brandLogo"
                            :src="brandLogo"
                            :alt="`Logo ${brandName}`"
                            class="size-full bg-surface-container-lowest object-contain p-1"
                        >
                        <AppIcon v-else name="account_balance" class="text-3xl" />
                    </div>
                    <div class="min-w-0">
                        <p class="truncate text-xl font-bold tracking-tight text-on-primary" :title="brandName">{{ brandName }}</p>
                        <p class="truncate text-xs font-semibold uppercase tracking-[0.14em] text-on-primary-container">{{ brandSubtitle }}</p>
                    </div>
                </Link>

                <Link href="/">
                    <AppButton variant="ghost" size="compact" class="!text-on-primary hover:!bg-on-primary/10 font-semibold" icon="arrow_back">
                        Kembali ke Beranda
                    </AppButton>
                </Link>
            </div>

            <!-- Central showcase — mini summary card ala hero storefront -->
            <div class="relative z-10 my-auto mx-auto w-full max-w-md space-y-7">
                <div ref="showcaseRef" class="showcase-stack will-change-transform">
                    <!-- Panel tile dekoratif: angka/nama kelompok di bawah adalah contoh ilustratif, bukan data lembaga. -->
                    <div class="rounded-xl border border-on-primary/15 bg-primary-container/60 p-5 card-shadow">
                        <div class="mb-3 flex items-center justify-between gap-2">
                            <p class="text-xs font-bold text-on-primary">Ringkasan hari ini</p>
                            <AppBadge tone="primary-soft" class="!text-on-primary-container">Periode berjalan</AppBadge>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <div class="summary-row rounded-lg border border-on-primary/10 bg-primary/40 p-3">
                                <p class="text-[11px] text-on-primary-container">Pengajuan baru</p>
                                <p class="mt-1 text-sm font-bold text-on-primary">Kelompok Melati III</p>
                            </div>
                            <div class="summary-row rounded-lg border border-on-primary/10 bg-primary/40 p-3">
                                <p class="text-[11px] text-on-primary-container">Setoran tercatat</p>
                                <p class="mt-1 font-mono text-sm font-bold tabular-nums text-on-primary">{{ money(983333) }}</p>
                            </div>
                        </div>
                        <div class="mt-3 rounded-lg border border-on-primary/10 bg-primary/40 p-3">
                            <p class="mb-1 text-xs font-bold text-on-primary">Angsuran menunggu</p>
                            <div class="summary-row flex items-center justify-between gap-3 border-t border-on-primary/10 py-2">
                                <span class="text-xs text-on-primary-container">Kelompok Mawar IV</span>
                                <AppBadge tone="warning-soft" class="!text-on-primary-container">KOL 2</AppBadge>
                            </div>
                            <div class="summary-row flex items-center justify-between gap-3 border-t border-on-primary/10 py-2">
                                <span class="text-xs text-on-primary-container">Kelompok Kenanga</span>
                                <AppBadge tone="success-soft" class="!text-on-primary-container">KOL 1</AppBadge>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="space-y-4">
                    <span class="mb-2 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <h2 class="brand-text text-3xl font-bold leading-snug tracking-tight text-on-primary lg:text-4xl">
                        Tata kelola keuangan BUMDesma di satu tempat.
                    </h2>
                    <p class="brand-text max-w-md text-sm leading-relaxed text-on-primary-container">
                        Pembukuan jurnal SAK EP, pemantauan pinjaman bergulir, dan LPJ Pack tahunan dihasilkan dari data yang sama — tanpa rekap ulang di luar aplikasi.
                    </p>
                </div>
            </div>

            <!-- Brand footer -->
            <footer class="brand-footer relative z-10 flex items-center justify-between border-t border-on-primary/15 pt-6 text-xs text-on-primary-container">
                <span class="flex items-center gap-1.5 font-semibold">
                    <AppIcon name="description" class="text-base text-tertiary-fixed-dim" /> Laporan SAK EP
                </span>
                <span class="flex items-center gap-1.5 font-semibold">
                    <AppIcon name="inventory" class="text-base text-tertiary-fixed-dim" /> LPJ Pack tahunan
                </span>
            </footer>
        </section>

        <!-- Right Form Panel -->
        <section class="flex flex-1 flex-col justify-between overflow-y-auto border-l border-outline-variant bg-surface-container-lowest p-6 sm:p-12 lg:p-16">
            <!-- Mobile top header -->
            <div class="mb-8 flex items-center justify-between lg:hidden">
                <Link href="/" class="flex min-w-0 items-center gap-2">
                    <div class="grid size-10 shrink-0 place-items-center overflow-hidden rounded-xl bg-primary text-on-primary">
                        <img
                            v-if="brandLogo"
                            :src="brandLogo"
                            :alt="`Logo ${brandName}`"
                            class="size-full bg-surface-container-lowest object-contain p-1"
                        >
                        <AppIcon v-else name="account_balance" class="text-2xl" />
                    </div>
                    <span class="truncate text-lg font-bold text-primary" :title="brandName">{{ brandName }}</span>
                </Link>

                <Link href="/">
                    <AppButton variant="ghost" size="compact" icon="arrow_back">Beranda</AppButton>
                </Link>
            </div>

            <!-- Form container -->
            <div ref="formContainerRef" class="my-auto mx-auto w-full max-w-md space-y-8 will-change-transform">
                <header class="form-anim-item space-y-3">
                    <span class="mb-1 block h-[3px] w-16 rounded-full bg-tertiary-fixed-dim" aria-hidden="true" />
                    <AppBadge tone="primary-soft">Portal Autentikasi Pengurus</AppBadge>
                    <h1 class="text-3xl font-bold tracking-tight text-primary">Masuk ke akun Anda</h1>
                    <p class="text-sm text-on-surface-variant">Masukkan kredensial pengguna terdaftar BUMDesma Anda.</p>
                </header>

                <div v-if="props.activeSession" class="form-anim-item space-y-4 rounded-xl border border-outline-variant bg-surface-container-low p-4">
                    <div class="flex items-start gap-3">
                        <div class="grid size-9 shrink-0 place-items-center rounded-lg bg-primary-fixed text-primary">
                            <AppIcon name="switch_account" class="text-xl" />
                        </div>
                        <p class="text-sm leading-relaxed text-on-surface-variant">
                            <span class="font-bold text-primary">Sesi aktif: {{ props.activeSession.name }}.</span>
                            Masuk sebagai akun lain akan mengakhiri sesi tersebut.
                        </p>
                    </div>
                    <AppCheckbox
                        v-model="form.switch_user"
                        variant="inline"
                        label="Ganti akun"
                    />
                </div>

                <form class="space-y-6" @submit.prevent="submit">
                    <div class="form-anim-item">
                        <AppInput
                            v-model="form.identifier"
                            label="Username atau Email"
                            icon="person"
                            autocomplete="username"
                            placeholder="Masukkan username atau email anda"
                            required
                            autofocus
                            :error="form.errors.identifier"
                        />
                    </div>

                    <div class="form-anim-item">
                        <AppInput
                            v-model="form.password"
                            label="Kata Sandi"
                            icon="lock"
                            :type="showPassword ? 'text' : 'password'"
                            autocomplete="current-password"
                            placeholder="••••••••"
                            required
                            :error="form.errors.password"
                        >
                            <template #trailing>
                                <div ref="eyeButtonRef">
                                    <AppIconButton
                                        :name="showPassword ? 'visibility_off' : 'visibility'"
                                        size="sm"
                                        tone="neutral"
                                        rounded="lg"
                                        :aria-label="showPassword ? 'Sembunyikan password' : 'Tampilkan password'"
                                        @click="togglePasswordVisibility"
                                    />
                                </div>
                            </template>
                        </AppInput>
                    </div>

                    <div class="form-anim-item flex items-center justify-between text-sm">
                        <AppCheckbox v-model="form.remember" variant="inline" label="Ingat saya di perangkat ini" />
                    </div>

                    <div class="form-anim-item">
                        <AppButton
                            type="submit"
                            variant="primary"
                            size="large"
                            class="w-full font-bold"
                            :loading="form.processing"
                            icon="login"
                        >
                            {{ form.processing ? 'Memeriksa akun...' : 'Masuk ke Dashboard' }}
                        </AppButton>
                    </div>

                    <div class="form-anim-item text-center">
                        <Link :href="route('password.request')" class="text-sm font-semibold text-primary hover:underline">
                            Lupa password?
                        </Link>
                    </div>
                </form>

                <!-- Divider -->
                <div class="form-anim-item relative py-2">
                    <div class="absolute inset-0 flex items-center" aria-hidden="true">
                        <div class="w-full border-t border-outline-variant"></div>
                    </div>
                    <div class="relative flex justify-center">
                        <span class="bg-surface-container-lowest px-4 text-xs font-semibold uppercase tracking-wider text-on-surface-variant">
                            atau lanjutkan dengan
                        </span>
                    </div>
                </div>

                <!-- Google login -->
                <a href="/auth/google/redirect?action=login" class="form-anim-item block w-full">
                    <AppButton type="button" variant="secondary" size="large" class="w-full font-semibold">
                        <template #icon>
                            <svg class="size-5 shrink-0" viewBox="0 0 24 24" aria-hidden="true">
                                <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>
                                <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
                                <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z"/>
                                <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z"/>
                            </svg>
                        </template>
                        Lanjutkan dengan Google
                    </AppButton>
                </a>

                <!-- Help card -->
                <div class="form-anim-item flex items-start gap-3 rounded-xl border border-outline-variant bg-surface-container-low p-4 text-xs leading-relaxed text-on-surface-variant">
                    <div class="mt-0.5 grid size-7 shrink-0 place-items-center rounded-lg bg-primary-fixed text-primary">
                        <AppIcon name="info" class="text-base" />
                    </div>
                    <div>
                        <p class="font-bold text-primary">Butuh bantuan akses?</p>
                        <p class="mt-0.5">Lupa kata sandi atau akun terblokir? Hubungi Administrator Utama BUMDesma atau Dinas PMD setempat.</p>
                    </div>
                </div>
            </div>

            <!-- Footer -->
            <footer class="mt-8 text-center text-xs font-medium text-outline">
                &copy; 2026 {{ brandName }}. Seluruh hak cipta dilindungi.
            </footer>
        </section>
    </main>
</template>
