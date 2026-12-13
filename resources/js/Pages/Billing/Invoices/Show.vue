<script setup>
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { ref, computed } from 'vue';
import AppAccordion from '../../../Components/AppAccordion.vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppIcon from '../../../Components/AppIcon.vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import AppRadioGroup from '../../../Components/AppRadioGroup.vue';
import { useCan } from '../../../composables/useCan';
import { useMoney } from '../../../composables/useMoney';
import SmartDataTable from '../../../Components/SmartDataTable.vue';

const { can } = useCan();
const { money } = useMoney();

const props = defineProps({
    invoice: { type: Object, required: true },
    channels: { type: Array, default: () => [] },
    active_payment: { type: Object, default: null },
    payments: { type: Array, default: () => [] },
});

const purposeLabels = {
    subscription: 'Langganan / perpanjangan aplikasi',
    setup: 'Biaya setup / onboarding',
    support: 'Dukungan / maintenance',
    training: 'Pelatihan',
    custom_dev: 'Pengembangan custom',
    other: 'Lainnya',
};

// Selected channel state
const selectedCategory = ref('qris'); // 'qris' | 'virtual_account'
const selectedMethod = ref('QRIS2');
const copiedField = ref('');

const categoryOptions = [
    { value: 'qris', label: 'QRIS (Scan Langsung)', icon: 'qr_code_scanner' },
    { value: 'virtual_account', label: 'Virtual Account Bank (VA)', icon: 'account_balance' },
];

const qrisChannels = computed(() => props.channels.filter((c) => c.group === 'qris' || c.code.includes('QRIS')));
const vaChannels = computed(() => props.channels.filter((c) => c.group === 'virtual_account' || c.code.endsWith('VA')));

// Auto-select first channel in list
if (props.active_payment?.method_code) {
    selectedMethod.value = props.active_payment.method_code;
    selectedCategory.value = props.active_payment.method_code.includes('QRIS') ? 'qris' : 'virtual_account';
}

const payForm = useForm({
    payment_method: selectedMethod.value,
});

const checkingStatus = ref(false);

function selectChannel(code, category) {
    selectedMethod.value = code;
    selectedCategory.value = category;
    payForm.payment_method = code;
}

function pay() {
    payForm.payment_method = selectedMethod.value;
    payForm.post(`/billing/invoices/${props.invoice.row_id}/pay`, {
        preserveScroll: true,
    });
}

function checkStatus() {
    checkingStatus.value = true;
    router.post(`/billing/invoices/${props.invoice.row_id}/check-status`, {}, {
        preserveScroll: true,
        onFinish: () => {
            checkingStatus.value = false;
        },
    });
}

const sendEmailForm = useForm({});

function sendEmail() {
    sendEmailForm.post(`/billing/invoices/${props.invoice.row_id}/send-email`, {
        preserveScroll: true,
    });
}

function copyToClipboard(text, fieldName) {
    if (!text) return;
    navigator.clipboard.writeText(String(text));
    copiedField.value = fieldName;
    setTimeout(() => {
        if (copiedField.value === fieldName) copiedField.value = '';
    }, 2500);
}


function tone(status) {
    if (status === 'paid') return 'success';
    if (status === 'overdue' || status === 'void' || status === 'failed' || status === 'expired' || status === 'cancelled') return 'error';
    if (status === 'partially_paid' || status === 'pending') return 'warning';
    return 'neutral';
}

function statusLabel(status) {
    return ({
        issued: 'Belum dibayar',
        partially_paid: 'Sebagian',
        paid: 'Lunas',
        overdue: 'Terlambat',
        void: 'Dibatalkan',
        draft: 'Draft',
        pending: 'Menunggu Pembayaran',
        failed: 'Gagal',
        expired: 'Kedaluwarsa',
        cancelled: 'Dibatalkan',
    })[status] || status;
}

function methodLabel(payment) {
    if (payment.method === 'manual') return 'Transfer Manual';
    if (payment.payment_name) return payment.payment_name;
    return 'Online (Tripay)';
}

const paymentColumns = [
    { key: 'method', label: 'Metode' },
    { key: 'status', label: 'Status' },
    { key: 'amount', label: 'Nominal' },
    { key: 'reference', label: 'Referensi / Kode Bayar' },
    { key: 'paid_at', label: 'Waktu' },
];
</script>

<template>
    <Head :title="`Tagihan ${invoice.number}`" />
    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <!-- Header -->
            <header class="flex flex-col justify-between gap-4 lg:flex-row lg:items-start">
                <div>
                    <Link href="/billing/invoices" class="text-sm font-medium text-primary hover:underline">
                        ← Kembali ke Daftar Tagihan
                    </Link>
                    <div class="mt-3 flex flex-wrap items-center gap-3">
                        <h1 class="text-2xl font-medium text-primary">{{ invoice.number }}</h1>
                        <AppBadge :tone="tone(invoice.status)">{{ statusLabel(invoice.status) }}</AppBadge>
                    </div>
                    <p class="mt-1 text-sm text-on-surface-variant">
                        {{ purposeLabels[invoice.purpose] || invoice.purpose || 'Tagihan' }}
                        · Jatuh tempo: <strong>{{ invoice.due_at || '—' }}</strong>
                        <span v-if="invoice.subscription"> · Paket: {{ invoice.subscription.plan?.name }}</span>
                    </p>
                </div>

                <div v-if="invoice.is_open && active_payment && can('billing.pay')" class="flex flex-wrap gap-2">
                    <AppButton
                        variant="secondary"
                        icon="refresh"
                        :loading="checkingStatus"
                        @click="checkStatus"
                    >
                        Cek Status Pembayaran
                    </AppButton>
                </div>
            </header>

            <!-- Payment Instruction Sheet (active in-app payment only) -->
            <AppCard v-if="invoice.is_open && active_payment" :padded="false">
                <template #header>
                    <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex min-w-0 items-center gap-3">
                            <span class="grid size-11 shrink-0 place-items-center rounded-xl bg-primary-container/40 text-primary">
                                <AppIcon :name="active_payment.qr_url ? 'qr_code_scanner' : 'account_balance'" size="24" />
                            </span>
                            <div class="min-w-0">
                                <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">
                                    {{ active_payment.qr_url ? 'QRIS' : 'Virtual Account' }}
                                </p>
                                <h2 class="truncate text-lg font-medium text-primary">{{ active_payment.payment_name }}</h2>
                            </div>
                        </div>
                        <AppBadge :tone="tone(invoice.status)">{{ statusLabel(invoice.status) }}</AppBadge>
                    </div>
                </template>

                <!-- QRIS -->
                <div v-if="active_payment.qr_url" class="space-y-4">
                    <p class="text-sm text-on-surface-variant">
                        Dapat dibayar dari semua bank dan e-wallet yang mendukung QRIS — BCA, Mandiri, BRI, BNI,
                        GoPay, OVO, DANA, ShopeePay, dan lainnya.
                    </p>

                    <div v-if="active_payment.qr_url" class="flex justify-center">
                        <div class="rounded-2xl border border-outline-variant bg-surface-container-lowest p-3 sm:p-4">
                            <img
                                :src="active_payment.qr_url"
                                alt="Kode QRIS pembayaran tagihan"
                                class="h-auto w-full max-w-[220px] object-contain sm:max-w-[260px]"
                            />
                        </div>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="rounded-xl bg-surface-container-low p-4">
                            <span class="text-xs font-medium text-on-surface-variant">Nominal Pembayaran</span>
                            <p class="mt-1 text-2xl font-medium tabular-nums text-primary">{{ money(active_payment.total_amount) }}</p>
                        </div>
                        <div class="rounded-xl bg-surface-container-low p-4">
                            <span class="text-xs font-medium text-on-surface-variant">Batas Waktu Pembayaran</span>
                            <p class="mt-1 text-2xl font-medium tabular-nums text-error">{{ active_payment.expired_time || '24 Jam' }}</p>
                        </div>
                    </div>

                    <div v-if="active_payment.instructions?.length" class="space-y-2">
                        <AppAccordion
                            v-for="(inst, i) in active_payment.instructions"
                            :key="i"
                            :title="inst.title"
                            icon="list_alt"
                            :default-open="i === 0"
                        >
                            <ol class="list-decimal space-y-1 pl-4">
                                <li v-for="(step, sIdx) in inst.steps" :key="sIdx" v-html="step"></li>
                            </ol>
                        </AppAccordion>
                    </div>

                    <AppAccordion
                        v-if="active_payment.qr_string"
                        title="Tidak bisa memindai QR?"
                        icon="content_copy"
                    >
                        <div class="space-y-3">
                            <p>Kode pembayaran alternatif untuk disalin, bukan nomor rekening.</p>
                            <p class="break-all rounded-lg bg-surface-container-low p-3 font-mono text-xs text-on-surface">
                                {{ active_payment.qr_string }}
                            </p>
                            <AppButton
                                size="compact"
                                variant="secondary"
                                icon="content_copy"
                                @click="copyToClipboard(active_payment.qr_string, 'qr_string')"
                            >
                                {{ copiedField === 'qr_string' ? 'Tersalin ✓' : 'Salin kode QRIS' }}
                            </AppButton>
                        </div>
                    </AppAccordion>

                    <div class="flex flex-col gap-2 sm:flex-row">
                        <AppButton
                            v-if="can('billing.view')"
                            icon="refresh"
                            :loading="checkingStatus"
                            @click="checkStatus"
                        >
                            Periksa Status Pembayaran
                        </AppButton>
                    </div>
                </div>

                <!-- Virtual Account -->
                <div v-else-if="active_payment.pay_code" class="space-y-4">
                    <div class="rounded-xl border border-outline-variant bg-surface-container-low p-4">
                        <span class="text-xs font-medium text-on-surface-variant">Nomor Virtual Account</span>
                        <p class="mt-1 break-all font-mono text-xl font-medium tabular-nums tracking-wider text-primary sm:text-2xl">
                            {{ active_payment.pay_code }}
                        </p>
                        <AppButton
                            class="mt-3"
                            size="compact"
                            icon="content_copy"
                            @click="copyToClipboard(active_payment.pay_code, 'va')"
                        >
                            {{ copiedField === 'va' ? 'Tersalin ✓' : 'Salin Nomor VA' }}
                        </AppButton>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="rounded-xl bg-surface-container-low p-4">
                            <span class="text-xs font-medium text-on-surface-variant">Nominal Transfer</span>
                            <p class="mt-1 text-2xl font-medium tabular-nums text-primary">{{ money(active_payment.total_amount) }}</p>
                        </div>
                        <div class="rounded-xl bg-surface-container-low p-4">
                            <span class="text-xs font-medium text-on-surface-variant">Batas Waktu Pembayaran</span>
                            <p class="mt-1 text-2xl font-medium tabular-nums text-error">{{ active_payment.expired_time || '24 Jam' }}</p>
                        </div>
                    </div>

                    <div v-if="active_payment.instructions?.length" class="space-y-2">
                        <AppAccordion
                            v-for="(inst, i) in active_payment.instructions"
                            :key="i"
                            :title="inst.title"
                            icon="list_alt"
                            :default-open="i === 0"
                        >
                            <ol class="list-decimal space-y-1 pl-4">
                                <li v-for="(step, sIdx) in inst.steps" :key="sIdx" v-html="step"></li>
                            </ol>
                        </AppAccordion>
                    </div>

                    <div class="flex flex-col gap-2 sm:flex-row">
                        <AppButton
                            v-if="can('billing.view')"
                            icon="refresh"
                            :loading="checkingStatus"
                            @click="checkStatus"
                        >
                            Periksa Status Pembayaran
                        </AppButton>
                    </div>
                </div>
            </AppCard>

            <!-- Main Content: Invoice Summary + Payment Channel Selection -->
            <div class="grid gap-6 lg:grid-cols-3">
                <!-- Summary Card -->
                <AppCard class="lg:col-span-1 h-fit">
                    <h2 class="font-medium text-primary text-lg">Rincian Tagihan</h2>
                    <dl class="mt-4 divide-y divide-outline-variant text-sm">
                        <div class="py-2.5 flex justify-between">
                            <dt class="text-on-surface-variant">Nominal Tagihan</dt>
                            <dd class="font-medium text-on-surface">{{ money(invoice.amount, invoice.currency) }}</dd>
                        </div>
                        <div class="py-2.5 flex justify-between">
                            <dt class="text-on-surface-variant">Sudah Dibayar</dt>
                            <dd class="font-medium text-secondary">{{ money(invoice.amount_paid, invoice.currency) }}</dd>
                        </div>
                        <div class="py-2.5 flex justify-between">
                            <dt class="text-on-surface-variant font-medium">Sisa Kewajiban</dt>
                            <dd class="text-lg font-medium text-primary">{{ money(invoice.remaining, invoice.currency) }}</dd>
                        </div>
                        <div class="py-2.5">
                            <dt class="text-on-surface-variant">Keperluan</dt>
                            <dd class="font-medium text-primary">{{ purposeLabels[invoice.purpose] || invoice.purpose }}</dd>
                        </div>
                        <div class="py-2.5">
                            <dt class="text-on-surface-variant">Deskripsi</dt>
                            <dd class="text-on-surface">{{ invoice.description || '—' }}</dd>
                        </div>
                        <div class="py-2.5 flex justify-between">
                            <dt class="text-on-surface-variant">Tanggal Diterbitkan</dt>
                            <dd class="text-on-surface">{{ invoice.issued_at || '—' }}</dd>
                        </div>
                    </dl>
                </AppCard>

                <!-- Payment Channels Card -->
                <AppCard v-if="invoice.is_open" class="lg:col-span-2 space-y-6">
                    <div>
                        <h2 class="font-medium text-primary text-lg">
                            {{ active_payment ? 'Pilih Metode Lain' : 'Pilih Metode Pembayaran Online' }}
                        </h2>
                        <p class="mt-1 text-sm text-on-surface-variant">
                            Pembayaran otomatis diverifikasi secara real-time via Tripay.
                        </p>
                    </div>

                    <AppRadioGroup
                        v-model="selectedCategory"
                        :options="categoryOptions"
                        label="Kategori Pembayaran"
                    />

                    <!-- Category 1: QRIS List -->
                    <div v-if="selectedCategory === 'qris'" class="space-y-3">
                        <div
                            v-for="ch in qrisChannels"
                            :key="ch.code"
                            class="flex cursor-pointer items-center justify-between rounded-xl border-2 p-4 transition"
                            :class="selectedMethod === ch.code ? 'border-primary bg-primary/5' : 'border-outline-variant hover:border-primary/40 bg-surface'"
                            @click="selectChannel(ch.code, 'qris')"
                        >
                            <div class="flex items-center gap-3">
                                <span class="grid size-10 place-items-center rounded-lg bg-surface-container text-primary">
                                    <AppIcon name="qr_code_scanner" size="24" />
                                </span>
                                <div>
                                    <p class="font-medium text-sm text-primary">{{ ch.name }}</p>
                                    <p class="text-xs text-on-surface-variant">Semua Mobile Banking & E-Wallet (BCA, Mandiri, BRI, GoPay, Dana, dll.)</p>
                                </div>
                            </div>
                            <AppRadioGroup
                                v-model="selectedMethod"
                                name="channel-qris"
                                label="Kanal QRIS"
                                hide-label
                                :options="[{ value: ch.code, label: ch.name }]"
                            />
                        </div>
                    </div>

                    <!-- Category 2: Virtual Account List -->
                    <div v-if="selectedCategory === 'virtual_account'" class="grid gap-3 sm:grid-cols-2">
                        <div
                            v-for="ch in vaChannels"
                            :key="ch.code"
                            class="flex cursor-pointer items-center justify-between rounded-xl border-2 p-3.5 transition"
                            :class="selectedMethod === ch.code ? 'border-primary bg-primary/5' : 'border-outline-variant hover:border-primary/40 bg-surface'"
                            @click="selectChannel(ch.code, 'virtual_account')"
                        >
                            <div class="flex items-center gap-3">
                                <span class="grid size-9 place-items-center rounded-lg bg-surface-container text-primary font-medium text-xs">
                                    {{ ch.code.replace('VA', '') }}
                                </span>
                                <div>
                                    <p class="font-medium text-xs text-primary">{{ ch.name }}</p>
                                    <p class="text-[10px] text-on-surface-variant">Verifikasi Otomatis</p>
                                </div>
                            </div>
                            <AppRadioGroup
                                v-model="selectedMethod"
                                name="channel-va"
                                label="Kanal Virtual Account"
                                hide-label
                                :options="[{ value: ch.code, label: ch.name }]"
                            />
                        </div>
                    </div>

                    <div class="pt-2 flex flex-col gap-2 sm:flex-row sm:items-center">
                        <AppButton
                            v-if="can('billing.pay')"
                            class="w-full sm:w-auto"
                            icon="payments"
                            :loading="payForm.processing"
                            @click="pay"
                        >
                            {{ active_payment ? 'Ganti ke Metode Ini' : 'Dapatkan Kode Pembayaran' }}
                        </AppButton>

                        <AppButton
                            v-if="can('billing.view')"
                            variant="secondary"
                            class="w-full sm:w-auto"
                            icon="email"
                            :loading="sendEmailForm.processing"
                            @click="sendEmail"
                        >
                            Kirim ke Email
                        </AppButton>
                    </div>
                </AppCard>

                <!-- Paid Status Card -->
                <AppCard v-else-if="invoice.status === 'paid'" class="lg:col-span-2 border border-secondary bg-secondary-container/30 p-6">
                    <div class="flex items-center gap-3">
                        <AppIcon name="check_circle" tone="success" size="28" container-size="12" container-shape="pill" />
                        <div>
                            <h2 class="text-xl font-medium text-secondary">Tagihan Telah Lunas</h2>
                            <p class="text-sm text-on-secondary-container">
                                Pembayaran telah diterima{{ invoice.paid_at ? ` pada ${invoice.paid_at}` : '' }}. Masa langganan aktif.
                            </p>
                        </div>
                    </div>
                </AppCard>
            </div>

            <!-- Payment History Table -->
            <AppCard :padded="false">
                <div class="border-b border-outline-variant px-6 py-4">
                    <h2 class="font-medium text-primary">Riwayat Transaksi Pembayaran</h2>
                </div>
                <div class="p-4">
                    <SmartDataTable
                        :rows="payments"
                        :columns="paymentColumns"
                        :pagination="{ current_page: 1, last_page: 1, from: 1, to: payments.length, total: payments.length }"
                        url="/billing/invoices"
                        search-placeholder="Cari pembayaran..."
                        search-label="Cari pembayaran"
                        empty-title="Belum ada catatan pembayaran"
                        empty-description="Riwayat transaksi pembayaran akan muncul di sini."
                    >
                        <template #cell-method="{ row }">
                            <span class="font-medium text-primary">{{ methodLabel(row) }}</span>
                        </template>
                        <template #cell-status="{ row }">
                            <AppBadge :tone="tone(row.status)">{{ statusLabel(row.status) }}</AppBadge>
                        </template>
                        <template #cell-amount="{ row }">
                            <span class="font-medium">{{ money(row.amount, invoice.currency) }}</span>
                        </template>
                        <template #cell-reference="{ row }">
                            <span v-if="row.pay_code" class="font-mono text-xs font-medium text-primary">{{ row.pay_code }}</span>
                            <span v-else class="font-mono text-xs">{{ row.reference || row.tripay_reference || '—' }}</span>
                        </template>
                        <template #cell-paid_at="{ row }">
                            <span class="text-xs text-on-surface-variant">{{ row.paid_at || '—' }}</span>
                        </template>
                    </SmartDataTable>
                </div>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
