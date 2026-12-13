<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import AppBadge from '../../../Components/AppBadge.vue';
import AppButton from '../../../Components/AppButton.vue';
import AppCard from '../../../Components/AppCard.vue';
import AppFileUpload from '../../../Components/AppFileUpload.vue';
import AppCheckbox from '../../../Components/AppCheckbox.vue';
import AppIcon from '../../../Components/AppIcon.vue';
import AppIconButton from '../../../Components/AppIconButton.vue';
import AppInput from '../../../Components/AppInput.vue';
import { useConfirm } from '../../../composables/useConfirm';
import AppModal from '../../../Components/AppModal.vue';
import AppSwitch from '../../../Components/AppSwitch.vue';
import AppTextarea from '../../../Components/AppTextarea.vue';
import AppTabs from '../../../Components/AppTabs.vue';
import SmartDataTable from '../../../Components/SmartDataTable.vue';
import ArtifactCard from '../../../Components/AssistantComponents/ArtifactCard.vue';
import ArtifactModal from '../../../Components/AssistantComponents/ArtifactModal.vue';
import ActionButton from '../../../Components/AssistantComponents/ActionButton.vue';
import PollCard from '../../../Components/AssistantComponents/PollCard.vue';
import AdminLayout from '../../../Layouts/AdminLayout.vue';

const props = defineProps({
    active_gateway: { type: String, default: 'duitku' },
    xendit: { type: Object, default: () => ({ secret_key: '', public_key: '', has_secret_key: false, mode: 'sandbox', default_method: 'QRIS' }) },
    duitku: { type: Object, default: () => ({ merchant_code: '', has_api_key: false, mode: 'sandbox', default_method: 'VC' }) },
    tripay: { type: Object, default: () => ({ merchant_code: '', has_api_key: false, has_private_key: false, mode: 'sandbox', default_method: 'QRIS2' }) },
    orchestrator: { type: Object, required: true },
    configuration: { type: Object, default: () => ({}) },
    tools: { type: Array, default: () => [] },
    stats: { type: Object, default: () => ({}) },
    global_ai_enabled: { type: Boolean, default: true },
});

const page = usePage();
const flash = computed(() => page.props.flash?.success);

// === Tripay Tab ===
const tripayModeOptions = [
    { value: 'sandbox', label: 'Sandbox (Pengujian / Test Mode)' },
    { value: 'production', label: 'Production (Live Transaction)' },
];

const tripayMethodOptions = [
    { value: 'QRIS2', label: 'QRIS (Semua Bank & E-Wallet)' },
    { value: 'BCAVA', label: 'BCA Virtual Account' },
    { value: 'BRIVA', label: 'BRI Virtual Account (BRIVA)' },
    { value: 'BNIVA', label: 'BNI Virtual Account' },
    { value: 'MANDIRIVA', label: 'Mandiri Virtual Account' },
    { value: 'PERMATAVA', label: 'Permata Virtual Account' },
    { value: 'CIMBVA', label: 'CIMB Niaga Virtual Account' },
    { value: 'BSIVA', label: 'BSI Virtual Account' },
    { value: 'DANAMONVA', label: 'Danamon Virtual Account' },
];

const tripayForm = useForm({
    merchant_code: props.tripay?.merchant_code || '',
    api_key: '',
    private_key: '',
    mode: props.tripay?.mode || 'sandbox',
    default_method: props.tripay?.default_method || 'QRIS2',
});

const submitTripay = () => {
    tripayForm.post('/admin/payment-gateways/tripay', {
        preserveScroll: true,
        onSuccess: () => showToast('Pengaturan Tripay tersimpan'),
    });
};

const tripayTestResult = ref(null);
const tripayTesting = ref(false);

const testTripayConnection = async () => {
    tripayTesting.value = true;
    tripayTestResult.value = null;
    try {
        const data = await apiCall('/admin/payment-gateways/tripay/test', { method: 'POST' });
        tripayTestResult.value = data;
        showToast(data.message, data.ok ? 'success' : 'error');
    } catch (e) {
        tripayTestResult.value = { ok: false, message: e.message };
        showToast(e.message, 'error');
    } finally {
        tripayTesting.value = false;
    }
};



const gatewayForm = useForm({
    gateway: props.active_gateway || 'duitku',
});

const setGateway = (gw) => {
    gatewayForm.gateway = gw;
    gatewayForm.post('/admin/payment-gateways/active', {
        preserveScroll: true,
        onSuccess: () => showToast(`Payment Gateway utama diubah ke ${gw.toUpperCase()}`),
    });
};


// === Xendit Tab ===
const xenditModeOptions = [
    { value: 'sandbox', label: 'Sandbox (Pengujian / Test Mode)' },
    { value: 'production', label: 'Production (Live Transaction)' },
];

const xenditMethodOptions = [
    { value: 'QRIS', label: 'QRIS Xendit (Semua Bank & E-Wallet)' },
    { value: 'BCA', label: 'BCA Virtual Account' },
    { value: 'BRI', label: 'BRI Virtual Account' },
    { value: 'BNI', label: 'BNI Virtual Account' },
    { value: 'MANDIRI', label: 'Mandiri Virtual Account' },
    { value: 'PERMATA', label: 'Permata Virtual Account' },
    { value: 'CREDIT_CARD', label: 'Kartu Kredit / Debit (Visa/Mastercard)' },
];

const xenditForm = useForm({
    secret_key: '',
    public_key: props.xendit?.public_key || '',
    callback_token: '',
    mode: props.xendit?.mode || 'sandbox',
    default_method: props.xendit?.default_method || 'QRIS',
});

const submitXendit = () => {
    xenditForm.post('/admin/payment-gateways/xendit', {
        preserveScroll: true,
        onSuccess: () => showToast('Pengaturan Xendit tersimpan'),
    });
};

const xenditTestResult = ref(null);
const xenditTesting = ref(false);

const testXenditConnection = async () => {
    xenditTesting.value = true;
    xenditTestResult.value = null;
    try {
        const data = await apiCall('/admin/payment-gateways/xendit/test', { method: 'POST' });
        xenditTestResult.value = data;
        showToast(data.message, data.ok ? 'success' : 'error');
    } catch (e) {
        xenditTestResult.value = { ok: false, message: e.message };
        showToast(e.message, 'error');
    } finally {
        xenditTesting.value = false;
    }
};

// === Duitku Tab ===
const duitkuModeOptions = [
    { value: 'sandbox', label: 'Sandbox (Pengujian / Test Mode)' },
    { value: 'production', label: 'Production (Live Transaction)' },
];

const duitkuMethodOptions = [
    { value: 'SP', label: 'ShopeePay / QRIS Duitku' },
    { value: 'BC', label: 'BCA Virtual Account' },
    { value: 'BR', label: 'BRI Virtual Account' },
    { value: 'BN', label: 'BNI Virtual Account' },
    { value: 'M2', label: 'Mandiri Virtual Account' },
    { value: 'VA', label: 'Permata Virtual Account' },
    { value: 'B1', label: 'CIMB Niaga Virtual Account' },
];

const duitkuForm = useForm({
    merchant_code: props.duitku?.merchant_code || '',
    api_key: '',
    mode: props.duitku?.mode || 'sandbox',
    default_method: props.duitku?.default_method || 'VC',
});

const submitDuitku = () => {
    duitkuForm.post('/admin/payment-gateways/duitku', {
        preserveScroll: true,
        onSuccess: () => showToast('Pengaturan Duitku tersimpan'),
    });
};

const duitkuTestResult = ref(null);
const duitkuTesting = ref(false);

const testDuitkuConnection = async () => {
    duitkuTesting.value = true;
    duitkuTestResult.value = null;
    try {
        const data = await apiCall('/admin/payment-gateways/duitku/test', { method: 'POST' });
        duitkuTestResult.value = data;
        showToast(data.message, data.ok ? 'success' : 'error');
    } catch (e) {
        duitkuTestResult.value = { ok: false, message: e.message };
        showToast(e.message, 'error');
    } finally {
        duitkuTesting.value = false;
    }
};

// === Tab state ===
const activeTab = ref('configuration');

// === Toast ===
const toast = ref(null);
let toastTimer = null;

const { confirm: askConfirm } = useConfirm();
function showToast(message, tone = 'success') {
    if (toastTimer) clearTimeout(toastTimer);
    toast.value = { message, tone };
    toastTimer = setTimeout(() => { toast.value = null; }, 3500);
}

// === CSRF ===
function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

// === Shared fetch helper ===
async function apiCall(url, options = {}) {
    const response = await fetch(url, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
            ...options.headers,
        },
        credentials: 'same-origin',
        ...options,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok || data.ok === false) {
        throw new Error(data.message || `HTTP ${response.status}`);
    }
    return data;
}

// =====================================================================
// OVERVIEW TAB
// =====================================================================

const testResult = ref(null);
const testLoading = ref(false);
async function testConnection() {
    testLoading.value = true;
    testResult.value = null;
    try {
        testResult.value = await apiCall('/admin/ai-assistant/tools/sync', { method: 'POST' });
    } catch (e) {
        testResult.value = { success: false, status: 'error', message: e.message };
    } finally {
        testLoading.value = false;
    }
}

// =====================================================================
// CONFIGURATION TAB — exactly ONE AI configuration per application
// =====================================================================

const tools = ref([...props.tools]);
watch(() => props.tools, (v) => { tools.value = [...v]; });

const configuration = ref({
    id: props.configuration?.id ?? null,
    application_id: props.configuration?.application_id ?? '',
    slug: props.configuration?.slug ?? '',
    name: props.configuration?.name ?? '',
    system_prompt: props.configuration?.system_prompt ?? '',
    is_active: props.configuration?.is_active ?? true,
    tool_ids: [...(props.configuration?.tool_ids ?? [])],
    updated_at: props.configuration?.updated_at ?? null,
});
const configurationSaving = ref(false);
const configurationToolIds = ref([...configuration.value.tool_ids]);

const configurationToolOptions = computed(() => tools.value.map((t) => ({
    value: t.id,
    label: t.name,
    description: t.description?.slice(0, 60) ?? '',
})));

function toggleConfigurationTool(toolId, checked) {
    const set = new Set(configurationToolIds.value);
    if (checked) set.add(toolId);
    else set.delete(toolId);
    configurationToolIds.value = [...set];
}

async function saveConfiguration() {
    configurationSaving.value = true;
    try {
        const data = await apiCall('/admin/ai-assistant/configuration', {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                name: configuration.value.name,
                system_prompt: configuration.value.system_prompt,
                is_active: configuration.value.is_active,
                tool_ids: configurationToolIds.value,
            }),
        });
        const saved = data.configuration ?? {};
        configuration.value = {
            ...configuration.value,
            ...saved,
            tool_ids: [...(saved.tool_ids ?? [])],
        };
        configurationToolIds.value = [...configuration.value.tool_ids];
        showToast(data.message || 'Konfigurasi AI disimpan.');
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        configurationSaving.value = false;
    }
}

// =====================================================================
// TOOLS TAB
// =====================================================================

const toolSyncing = ref(false);
async function syncTools() {
    toolSyncing.value = true;
    try {
        const data = await apiCall('/admin/ai-assistant/tools/sync', { method: 'POST' });
        showToast(data.message || 'Sinkronisasi selesai.');
        await refreshTools();
    } catch (e) {
        showToast(e.message, 'error');
    } finally {
        toolSyncing.value = false;
    }
}
async function toggleTool(tool, field) {
    try {
        const payload = { [field]: ! tool[field] };
        await apiCall(`/admin/ai-assistant/tools/${tool.id}`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });
        await refreshTools();
        showToast('Tool diperbarui.');
    } catch (e) {
        showToast(e.message, 'error');
    }
}
async function refreshTools() {
    try {
        const data = await apiCall('/admin/ai-assistant/tools', { method: 'GET' });
        tools.value = data.tools;
    } catch (e) {
        showToast(e.message, 'error');
    }
}

const toolModal = ref({ open: false, tool: null });
function openToolDetail(tool) {
    toolModal.value = { open: true, tool };
}

// =====================================================================
// KNOWLEDGE BASE TAB
// =====================================================================

const docs = ref({ loading: false, items: [], error: '' });
const docModal = ref({ open: false, doc: null });
const uploadForm = reactive({ title: '', file: null });
const uploadDragOver = ref(false);
const uploadFileName = ref('');
const uploadResult = ref(null);
const uploadLoading = ref(false);

async function fetchDocuments() {
    docs.value.loading = true;
    docs.value.error = '';
    try {
        const data = await apiCall('/admin/ai-assistant/documents', { method: 'GET' });
        docs.value = { loading: false, items: data.documents.data ?? [], error: '' };
    } catch (e) {
        docs.value = { loading: false, items: [], error: e.message };
    }
}

function onUploadModelChange(file) {
    uploadForm.file = file;
    uploadFileName = file?.name ?? '';
}
function onUploadDrop(e) {
    e.preventDefault();
    uploadDragOver.value = false;
    const f = e.dataTransfer?.files?.[0] ?? null;
    setUploadFile(f);
}
function setUploadFile(f) {
    if (!f) return;
    const allowed = ['text/plain', 'text/markdown', 'text/html', 'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    const ext = (f.name.split('.').pop() || '').toLowerCase();
    if (!allowed.includes(f.type) && !['txt', 'md', 'html', 'pdf', 'docx'].includes(ext)) {
        uploadResult.value = { ok: false, message: 'Tipe file tidak didukung.' };
        return;
    }
    uploadForm.file = f;
    uploadFileName.value = f.name;
    uploadResult.value = null;
    if (!uploadForm.title) uploadForm.title = f.name.replace(/\.[^.]+$/, '');
}

async function submitUpload() {
    if (!uploadForm.file) return;
    uploadResult.value = null;
    uploadLoading.value = true;
    try {
        const fd = new FormData();
        if (uploadForm.title) fd.append('title', uploadForm.title);
        fd.append('file', uploadForm.file);
        const data = await apiCall('/admin/ai-assistant/upload', {
            method: 'POST',
            body: fd,
        });
        uploadResult.value = { ok: true, message: `Berhasil ingest: ${data.document.title}` };
        uploadFileName.value = '';
        uploadForm.file = null;
        uploadForm.title = '';
        await fetchDocuments();
    } catch (e) {
        uploadResult.value = { ok: false, message: e.message };
    } finally {
        uploadLoading.value = false;
    }
}

async function viewDocument(doc) {
    try {
        const data = await apiCall(`/admin/ai-assistant/documents/${doc.id}`, { method: 'GET' });
        docModal.value = { open: true, doc: data.document };
    } catch (e) {
        showToast(e.message, 'error');
    }
}
async function deleteDocument(doc) {
    const ok = await askConfirm({
        title: 'Hapus Dokumen',
        message: `Hapus dokumen "${doc.title}"? Knowledge source juga akan dihapus jika kosong.`,
    });
    if (!ok) return;
    try {
        const data = await apiCall(`/admin/ai-assistant/documents/${doc.id}`, { method: 'DELETE' });
        showToast(data.message || 'Dokumen dihapus.');
        await fetchDocuments();
    } catch (e) {
        showToast(e.message, 'error');
    }
}

// =====================================================================
// TEST CHAT TAB
// =====================================================================

const chatMessages = ref([]);
const chatInput = ref('');
const chatBusy = ref(false);
const chatTyping = ref(false);
const chatTypingLabel = ref('Sedang mengetik');
const chatListEl = ref(null);
let chatAbort = null;
let chatSeq = 0;

const submittedComponentsTest = reactive(new Map());
const activeArtifactTest = ref(null);
const treeCacheTest = new WeakMap();
function blocksFor(msg) {
    if (!msg || !msg.content) return [];
    let tree = treeCacheTest.get(msg);
    if (!tree) {
        tree = parseMarkdownTree(msg.content);
        treeCacheTest.set(msg, tree);
    }
    return tree;
}
function openArtifact(block) {
    activeArtifactTest.value = block;
}
function onComponentSubmitTest(block, payload) {
    if (submittedComponentsTest.has(block.id)) return;
    submittedComponentsTest.set(block.id, payload);
    const text = payload === '__skip__' ? '(lewati)' : String(payload);
    pushChat({ role: 'user', content: text });
    sendChatTest(text);
}

function pushChat(msg) {
    const id = ++chatSeq;
    chatMessages.value.push({ id, ...msg });
    nextTick(scrollChatBottom);
    return chatMessages.value[chatMessages.value.length - 1];
}

function parseSseBuffer(buffer) {
    const blocks = buffer.split('\n\n');
    const rest = blocks.pop() ?? '';
    const events = [];
    for (const block of blocks) {
        let event = 'message';
        const dataLines = [];
        for (const line of block.split('\n')) {
            if (line.startsWith('event:')) event = line.slice(6).trim();
            else if (line.startsWith('data:')) dataLines.push(line.slice(5).trim());
        }
        if (!dataLines.length) continue;
        let data = dataLines.join('\n');
        try { data = JSON.parse(data); } catch { /* keep raw */ }
        events.push({ event, data });
    }
    return { events, rest };
}

async function readSseStream(response, onEvent) {
    if (!response.ok) throw new Error(`HTTP ${response.status}: ${await response.text()}`);
    const reader = response.body?.getReader();
    if (!reader) throw new Error('Stream tidak tersedia.');
    const decoder = new TextDecoder();
    let buffer = '';
    while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        buffer += decoder.decode(value, { stream: true });
        const { events, rest } = parseSseBuffer(buffer);
        buffer = rest;
        for (const e of events) onEvent(e.event, e.data);
    }
    if (buffer.trim()) {
        const { events } = parseSseBuffer(buffer + '\n\n');
        for (const e of events) onEvent(e.event, e.data);
    }
}

function handleChatEvent(event, data, assistantMsg) {
    if (event === 'text') {
        const delta = typeof data === 'string' ? data : (data?.delta ?? '');
        if (delta) {
            if (assistantMsg.id === null) {
                assistantMsg.content = delta;
                chatTyping.value = false;
                const ref = pushChat({ role: 'assistant', content: assistantMsg.content });
                assistantMsg.id = ref.id;
            } else {
                assistantMsg.content += delta;
                const target = chatMessages.value.find((m) => m.id === assistantMsg.id);
                if (target) target.content = assistantMsg.content;
            }
            nextTick(scrollChatBottom);
        }
        return;
    }
    if (event === 'tool_use') {
        chatTyping.value = true;
        chatTypingLabel.value = 'Mencari data…';
        nextTick(scrollChatBottom);
        return;
    }
    if (event === 'tool_result') {
        chatTyping.value = true;
        chatTypingLabel.value = 'Menyusun jawaban…';
        nextTick(scrollChatBottom);
        return;
    }
    if (event === 'confirmation_required') {
        chatTyping.value = false;
        const summary = data?.summary ?? 'Aksi perlu konfirmasi.';
        pushChat({ role: 'assistant', content: `⚠️ï¸ **Konfirmasi diperlukan:** ${summary}` });
        return;
    }
    if (event === 'error') {
        chatTyping.value = false;
        const msg = data?.message || 'Terjadi kesalahan.';
        if (assistantMsg.id === null) {
            assistantMsg.content = msg;
            assistantMsg.id = chatMessages.value.length + 1;
            pushChat({ role: 'error', content: msg });
        }
        return;
    }
}

async function sendChatTest(content) {
    const assistantMsg = { id: null, content: '' };
    chatBusy.value = true;
    chatTyping.value = true;
    chatTypingLabel.value = 'Sedang mengetik';
    chatAbort = new AbortController();
    try {
        const res = await fetch('/admin/ai-assistant/chat', {
            method: 'POST',
            headers: {
                Accept: 'text/event-stream',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            credentials: 'same-origin',
            body: JSON.stringify({ message: content }),
            signal: chatAbort.signal,
        });
        await readSseStream(res, (event, data) => handleChatEvent(event, data, assistantMsg));
        if (!assistantMsg.id) {
            assistantMsg.id = chatMessages.value.length + 1;
            pushChat({ role: 'assistant', content: assistantMsg.content || 'Tidak ada respon.' });
        }
    } catch (e) {
        if (e.name !== 'AbortError') {
            const msg = e?.message || 'Gagal mengirim pesan.';
            if (assistantMsg.id === null) {
                assistantMsg.content = msg;
                assistantMsg.id = chatMessages.value.length + 1;
                pushChat({ role: 'error', content: msg });
            }
        }
    } finally {
        chatTyping.value = false;
        chatBusy.value = false;
        chatAbort = null;
        nextTick(scrollChatBottom);
    }
}

async function scrollChatBottom() {
    await nextTick();
    if (chatListEl.value) chatListEl.value.scrollTop = chatListEl.value.scrollHeight;
}

async function sendChat() {
    const content = chatInput.value.trim();
    if (!content || chatBusy.value) return;
    chatInput.value = '';
    pushChat({ role: 'user', content });
    await sendChatTest(content);
}

function cancelChat() {
    chatAbort?.abort();
    chatBusy.value = false;
    chatTyping.value = false;
}

function clearChat() {
    chatMessages.value = [];
    submittedComponentsTest.clear();
}

// =====================================================================
// ACTIVITY TAB
// =====================================================================

const conversations = ref({ loading: false, items: [], error: '' });
const auditLogs = ref({ loading: false, items: [], error: '' });

async function fetchConversations() {
    conversations.value.loading = true;
    try {
        const data = await apiCall('/admin/ai-assistant/conversations', { method: 'GET' });
        conversations.value = { loading: false, items: data.conversations, error: '' };
    } catch (e) {
        conversations.value = { loading: false, items: [], error: e.message };
    }
}
async function fetchAuditLogs() {
    auditLogs.value.loading = true;
    try {
        const data = await apiCall('/admin/ai-assistant/audit-logs', { method: 'GET' });
        auditLogs.value = { loading: false, items: data.logs, error: '' };
    } catch (e) {
        auditLogs.value = { loading: false, items: [], error: e.message };
    }
}

// =====================================================================
// Lifecycle / watchers
// =====================================================================

watch(activeTab, (tab) => {
    if (tab === 'knowledge') fetchDocuments();
    if (tab === 'activity') { fetchConversations(); fetchAuditLogs(); }
    if (tab === 'chat') nextTick(scrollChatBottom);
});

function formatBytes(n) {
    if (!n) return '0 B';
    const u = ['B', 'KB', 'MB', 'GB'];
    let v = n;
    let i = 0;
    while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
    return `${v.toFixed(1)} ${u[i]}`;
}
function formatDate(iso) {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleString('id-ID', {
            day: '2-digit', month: 'short', year: 'numeric',
            hour: '2-digit', minute: '2-digit',
        });
    } catch { return iso; }
}
function formatTime(iso) {
    if (!iso) return '—';
    try {
        return new Date(iso).toLocaleString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    } catch { return iso; }
}

// SmartDataTable config — every table on this page uses the shared component.
const toolTableColumns = [
    { key: 'name', label: 'Tool', sortable: false },
    { key: 'is_registered', label: 'Registry', class: 'text-center' },
    { key: 'requires_confirmation', label: 'Konfirmasi', class: 'text-center' },
    { key: 'is_active', label: 'Aktif', class: 'text-center' },
];
const documentTableColumns = [
    { key: 'title', label: 'Judul' },
    { key: 'format', label: 'Format' },
    { key: 'content_length', label: 'Ukuran', class: 'text-right' },
    { key: 'chunks_count', label: 'Chunks', class: 'text-right' },
    { key: 'created_at', label: 'Diupload' },
];
const conversationTableColumns = [
    { key: 'channel', label: 'Channel' },
    { key: 'messages_count', label: 'Pesan', class: 'text-right' },
    { key: 'started_at', label: 'Mulai' },
    { key: 'last_activity_at', label: 'Aktivitas' },
];
const auditTableColumns = [
    { key: 'created_at', label: 'Waktu' },
    { key: 'actor', label: 'Aktor' },
    { key: 'action', label: 'Action' },
    { key: 'entity', label: 'Entity' },
];

function tablePagination(rows) {
    return { current_page: 1, last_page: 1, from: rows.length ? 1 : 0, to: rows.length, total: rows.length };
}

const aiTabs = [
    { key: 'configuration', label: 'Konfigurasi AI', icon: 'tune' },
    { key: 'tools', label: 'AI Tools', icon: 'build' },
    { key: 'knowledge', label: 'Knowledge Base (RAG)', icon: 'library_books' },
    { key: 'chat', label: 'Test Chat', icon: 'chat' },
    { key: 'activity', label: 'Aktivitas Log', icon: 'history' },
];

onMounted(() => {
    fetchDocuments();
});
onBeforeUnmount(() => {
    if (toastTimer) clearTimeout(toastTimer);
    chatAbort?.abort();
});
</script>

<template>
    <Head title="AI Assistant Control Panel" />
    <AdminLayout>
        <div class="mx-auto max-w-7xl space-y-6">
            <header class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-medium text-primary sm:text-3xl">AI Assistant Control Panel</h1>
                    <p class="mt-1 text-on-surface-variant">Kelola Konfigurasi AI tunggal, Tools, Knowledge Base (RAG), Live Test Chat, dan Monitor Aktivitas Log In-Process.</p>
                </div>
                <div class="flex items-center gap-3">
                    <AppBadge tone="success">In-process</AppBadge>
                </div>
            </header>

            <!-- Global AI Disabled Warning Banner -->
            <AppCard v-if="!global_ai_enabled" class="border-error-container bg-error-container/20">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-center gap-3">
                        <AppIcon name="warning" tone="error" container-size="9" container-shape="pill" />
                        <div>
                            <div class="flex items-center gap-2">
                                <p class="text-sm font-medium text-primary">Kunci global AI sedang OFF</p>
                                <AppBadge tone="error">Nonaktif</AppBadge>
                            </div>
                            <p class="mt-0.5 text-xs text-on-surface-variant">
                                Master kill-switch platform sedang nonaktif. Layanan asisten AI mati untuk seluruh tenant.
                            </p>
                        </div>
                    </div>
                    <div class="flex shrink-0 items-center">
                        <Link href="/admin/features">
                            <AppButton variant="primary" size="compact" icon="toggle_on">
                                Kelola Sakelar Fitur
                            </AppButton>
                        </Link>
                    </div>
                </div>
            </AppCard>

            <!-- Flash success -->
            <AppCard v-if="flash">
                <div class="flex items-center gap-3">
                    <div class="grid size-10 shrink-0 place-items-center rounded-full bg-secondary-container text-secondary">✓</div>
                    <p class="font-medium text-primary">{{ flash.message }}</p>
                </div>
            </AppCard>

            <!-- Navigation Tabs -->
            <AppTabs
                v-model="activeTab"
                :items="aiTabs"
                variant="pills-bar"
                aria-label="Tab AI Assistant"
            />

            <!-- ============= CONFIGURATION TAB ============= -->
            <div v-if="activeTab === 'configuration'" class="space-y-6">
                <AppCard>
                    <form class="space-y-5" @submit.prevent="saveConfiguration">
                        <header class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 class="text-lg font-medium text-primary">Konfigurasi AI</h2>
                                <p class="mt-0.5 text-xs text-on-surface-variant">Satu konfigurasi untuk seluruh aplikasi SIDBM (persona, system prompt, tool aktif).</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <AppBadge tone="primary">Aplikasi: {{ configuration.application_id || 'sidbm' }}</AppBadge>
                                <AppBadge :tone="configuration.is_active ? 'success' : 'neutral'">{{ configuration.is_active ? 'Aktif' : 'Nonaktif' }}</AppBadge>
                            </div>
                        </header>

                        <AppInput v-model="configuration.name" label="Nama Asisten" placeholder="Contoh: Asisten SIDBM" hint="Nama yang ditampilkan pada widget chat." />

                        <AppTextarea
                            v-model="configuration.system_prompt"
                            label="System Prompt"
                            placeholder="Deskripsikan peran, gaya bahasa, dan batasan asisten SIDBM…"
                            :rows="10"
                            hint="Instruksi tetap untuk seluruh pengguna di semua tenant."
                        />

                        <AppSwitch
                            v-model="configuration.is_active"
                            field
                            label="Status Konfigurasi"
                            description="Aktif"
                        />

                        <div class="space-y-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h3 class="text-sm font-medium uppercase tracking-wider text-primary">Tool Aktif</h3>
                                <span class="text-xs text-on-surface-variant">{{ configurationToolIds.length }} dari {{ tools.length }} tool dipilih</span>
                            </div>
                            <p v-if="tools.length === 0" class="text-xs text-on-surface-variant">Belum ada tool terdaftar. Sinkronkan dari registry pada tab AI Tools.</p>
                            <div v-else class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                                <div v-for="t in tools" :key="t.id" class="rounded-xl border border-outline-variant bg-surface-container-lowest px-4 py-3">
                                    <AppCheckbox
                                        :model-value="configurationToolIds"
                                        :value="t.id"
                                        variant="inline"
                                        :label="t.name"
                                        :description="t.is_registered ? 'Terdaftar di registry' : 'Tertinggal dari registry'"
                                        @update:model-value="configurationToolIds = $event"
                                    />
                                </div>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-outline-variant pt-4">
                            <p class="text-xs text-on-surface-variant">Terakhir diperbarui: {{ formatDate(configuration.updated_at) }}</p>
                            <AppButton type="submit" icon="save" :loading="configurationSaving">Simpan Konfigurasi</AppButton>
                        </div>
                    </form>
                </AppCard>
            </div>

            <!-- ============= TOOLS TAB ============= -->
            <div v-else-if="activeTab === 'tools'" class="space-y-6">
                <AppCard>
                    <header class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-medium text-primary">Tool Registry & Sinkronisasi</h2>
                            <p class="mt-0.5 text-xs text-on-surface-variant">Tools ter-register via <code class="rounded bg-surface-container px-1 py-0.5 text-xs">ToolHandler</code>. Sync dari codebase untuk materialisasi DB row.</p>
                        </div>
                        <AppButton icon="sync" :loading="toolSyncing" @click="syncTools">Sinkronkan dari Registry</AppButton>
                    </header>

                    <div v-if="tools.length === 0" class="rounded-xl border border-dashed border-outline-variant bg-surface-container-lowest px-4 py-10 text-center">
                        <AppIcon name="build" class="text-4xl text-on-surface-variant" />
                        <p class="mt-2 text-sm text-on-surface-variant">Belum ada tool di DB. Klik "Sinkronkan" untuk menarik dari registry.</p>
                    </div>
                    <template v-else>
                        <SmartDataTable
                        :rows="tools"
                        :columns="toolTableColumns"
                        :pagination="tablePagination(tools)"
                        url="/admin/ai-assistant"
                        search-label="Cari tool"
                        search-placeholder="Cari nama tool…"
                        empty-title="Belum ada tool"
                        empty-description="Klik Sinkronkan untuk menarik tool dari registry."
                    >
                        <template #cell-name="{ row }">
                            <p class="font-mono text-xs font-medium text-primary">{{ row.name }}</p>
                            <p class="mt-0.5 line-clamp-1 text-xs text-on-surface-variant">{{ row.description }}</p>
                        </template>
                        <template #cell-is_registered="{ row }">
                            <AppBadge :tone="row.is_registered ? 'success' : 'warning'">{{ row.is_registered ? 'Terdaftar' : 'Tertinggal' }}</AppBadge>
                        </template>
                        <template #cell-requires_confirmation="{ row }">
                            <AppIconButton
                                size="sm"
                                :tone="row.requires_confirmation ? 'warning' : 'neutral'"
                                :name="row.requires_confirmation ? 'lock' : 'lock_open'"
                                :tooltip="row.requires_confirmation ? 'Wajib konfirmasi' : 'Tanpa konfirmasi'"
                                @click="toggleTool(row, 'requires_confirmation')"
                            />
                        </template>
                        <template #cell-is_active="{ row }">
                            <AppIconButton
                                size="sm"
                                :tone="row.is_active ? 'success' : 'neutral'"
                                :name="row.is_active ? 'toggle_on' : 'toggle_off'"
                                :tooltip="row.is_active ? 'Aktif' : 'Nonaktif'"
                                @click="toggleTool(row, 'is_active')"
                            />
                        </template>
                        <template #actions="{ row }">
                            <AppIconButton size="sm" name="info" tooltip="Detail" @click="openToolDetail(row)" />
                        </template>
                        </SmartDataTable>
                    </template>
                </AppCard>
            </div>

            <!-- ============= KNOWLEDGE BASE TAB ============= -->
            <div v-else-if="activeTab === 'knowledge'" class="space-y-6">
                <AppCard>
                    <header class="mb-4">
                        <h2 class="text-lg font-medium text-primary">Upload Dokumen RAG</h2>
                        <p class="mt-0.5 text-xs text-on-surface-variant">File akan di-chunk dan di-embed untuk retrieval.</p>
                    </header>
                    <form class="space-y-4" @submit.prevent="submitUpload">
                        <AppInput v-model="uploadForm.title" label="Judul (opsional)" placeholder="Mis. Buku Pedoman Koperasi 2024" />
                        <div>
                            <label class="mb-1 block text-sm font-medium text-primary">File</label>
                            <label
                                class="flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 border-dashed border-outline-variant bg-surface-container-lowest px-4 py-6 text-center transition-colors hover:border-primary"
                                :class="uploadDragOver ? 'border-primary bg-primary/5' : ''"
                                @dragover.prevent="uploadDragOver = true"
                                @dragleave.prevent="uploadDragOver = false"
                                @drop="onUploadDrop"
                            >
                                <AppIcon name="upload_file" class="text-2xl text-on-surface-variant" />
                                <p class="text-sm text-on-surface-variant">
                                    <span class="font-medium text-primary">Klik untuk pilih</span> atau drop file di sini
                                </p>
                                <p class="text-xs text-on-surface-variant">PDF / DOCX / MD / HTML / TXT — maks 20 MB</p>
                                <AppFileUpload
                                    :model-value="uploadForm.file"
                                    label="Dokumen asisten"
                                    hide-label
                                    accept=".pdf,.docx,.md,.markdown,.html,.htm,.txt,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,text/plain,text/markdown,text/html"
                                    @update:model-value="onUploadModelChange"
                                />
                            </label>
                            <p v-if="uploadFileName" class="mt-2 text-xs text-on-surface-variant">
                                Dipilih: <span class="font-medium">{{ uploadFileName }}</span>
                            </p>
                        </div>
                        <p v-if="uploadResult" class="text-xs" :class="uploadResult.ok ? 'text-success' : 'text-error'">{{ uploadResult.message }}</p>
                        <div class="flex justify-end gap-2 border-t border-outline-variant pt-4">
                            <AppButton type="submit" icon="upload" :loading="uploadLoading" :disabled="!uploadForm.file">Upload &amp; Ingest</AppButton>
                        </div>
                    </form>
                </AppCard>

                <AppCard>
                    <header class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-medium text-primary">Dokumen Terupload</h2>
                            <p class="mt-0.5 text-xs text-on-surface-variant">Total {{ docs.items.length }} dokumen aktif.</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <AppButton type="button" variant="secondary" size="compact" icon="refresh" :loading="docs.loading" @click="fetchDocuments">
                                Refresh
                            </AppButton>
                        </div>
                    </header>

                    <div v-if="docs.loading" class="rounded-xl bg-surface-container-lowest px-4 py-8 text-center text-sm text-on-surface-variant">Memuat…</div>
                    <AppCard v-else-if="docs.error" class="border-tertiary bg-tertiary-fixed/30 text-tertiary">{{ docs.error }}</AppCard>
                    <template v-else>
                        <SmartDataTable
                        :key="docs.items.length"
                        :rows="docs.items"
                        :columns="documentTableColumns"
                        :pagination="tablePagination(docs.items)"
                        url="/admin/ai-assistant"
                        search-label="Cari dokumen"
                        search-placeholder="Cari judul dokumen…"
                        empty-title="Belum ada dokumen"
                        empty-description="Upload file di atas untuk mulai membangun knowledge base."
                    >
                        <template #cell-title="{ row }">
                            <p class="font-medium text-primary">{{ row.title }}</p>
                            <p v-if="row.preview" class="mt-0.5 line-clamp-1 text-xs text-on-surface-variant">{{ row.preview }}</p>
                        </template>
                        <template #cell-format="{ row }">
                            <AppBadge tone="neutral">{{ (row.format || '—').toUpperCase() }}</AppBadge>
                        </template>
                        <template #cell-content_length="{ row }">{{ formatBytes(row.content_length) }}</template>
                        <template #cell-chunks_count="{ row }">{{ row.chunks_count ?? '—' }}</template>
                        <template #cell-created_at="{ row }">{{ formatDate(row.created_at) }}</template>
                        <template #actions="{ row }">
                            <AppIconButton size="sm" name="visibility" tooltip="Lihat detail" @click="viewDocument(row)" />
                            <AppIconButton size="sm" name="delete" tone="danger" tooltip="Hapus" @click="deleteDocument(row)" />
                        </template>
                        </SmartDataTable>
                    </template>
                </AppCard>
            </div>

            <!-- ============= TEST CHAT TAB ============= -->
            <div v-else-if="activeTab === 'chat'" class="space-y-4">
                <AppCard>
                    <header class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-medium text-primary">Test Chat</h2>
                            <p class="mt-0.5 text-xs text-on-surface-variant">Streaming SSE ke AgentLoop in-process.</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <AppButton v-if="chatMessages.length" type="button" variant="secondary" size="compact" icon="delete_sweep" @click="clearChat">
                                Reset
                            </AppButton>
                        </div>
                    </header>

                    <div ref="chatListEl" class="min-h-96 max-h-[28rem] space-y-2 overflow-y-auto rounded-lg bg-surface p-3">
                        <p v-if="!chatMessages.length" class="text-center text-xs text-on-surface-variant">Belum ada percakapan.</p>
                        <div v-for="msg in chatMessages" :key="msg.id" class="flex" :class="msg.role === 'user' ? 'justify-end' : 'justify-start'">
                            <div
                                class="max-w-[85%] rounded-2xl px-3 py-2 text-sm leading-relaxed"
                                :class="msg.role === 'user'
                                    ? 'rounded-br-sm bg-primary text-on-primary whitespace-pre-wrap'
                                    : msg.role === 'error'
                                        ? 'rounded-bl-sm border border-error/40 bg-error-container text-error'
                                        : 'rounded-bl-sm border border-outline-variant bg-surface-container-lowest text-primary'"
                            >
                                <template v-if="msg.role === 'user' || msg.role === 'error'">{{ msg.content }}</template>
                                <div v-else class="flex flex-col gap-2">
                                    <template v-for="block in blocksFor(msg)" :key="block.id">
                                        <h1 v-if="block.type === 'heading' && block.level === 1" class="text-base font-medium">{{ block.text }}</h1>
                                        <h2 v-else-if="block.type === 'heading' && block.level === 2" class="text-sm font-medium">{{ block.text }}</h2>
                                        <h3 v-else-if="block.type === 'heading' && block.level === 3" class="text-sm font-medium">{{ block.text }}</h3>
                                        <!-- eslint-disable-next-line vue/no-v-html -->
                                        <div v-else-if="block.type === 'paragraph' || block.type === 'code'" class="assistant-md-body" v-html="block.html" />
                                        <ArtifactCard v-else-if="block.type === 'artifact'" :block="block" @open="openArtifact(block)" />
                                        <ActionButton v-else-if="block.type === 'button'" :block="block" @submit="(payload) => onComponentSubmitTest(block, payload)" />
                                        <PollCard v-else-if="block.type === 'poll'" :block="block" :submitted="submittedComponentsTest.get(block.id) ?? null" @submit="(payload) => onComponentSubmitTest(block, payload)" />
                                    </template>
                                </div>
                            </div>
                        </div>
                        <div v-if="chatTyping" class="flex justify-start" :aria-label="chatTypingLabel">
                            <div class="flex max-w-[85%] items-center gap-2 rounded-2xl rounded-bl-sm border border-outline-variant bg-surface-container-lowest px-3 py-2">
                                <span class="flex items-center gap-1">
                                    <span class="inline-block size-1.5 animate-bounce rounded-full bg-on-surface/40 [animation-delay:0s]" />
                                    <span class="inline-block size-1.5 animate-bounce rounded-full bg-on-surface/40 [animation-delay:150ms]" />
                                    <span class="inline-block size-1.5 animate-bounce rounded-full bg-on-surface/40 [animation-delay:300ms]" />
                                </span>
                                <span class="text-xs text-on-surface-variant">{{ chatTypingLabel }}</span>
                            </div>
                        </div>
                    </div>

                    <form class="mt-3 flex items-end gap-2" @submit.prevent="sendChat">
                        <AppTextarea
                            v-model="chatInput"
                            label="Pertanyaan"
                            hide-label
                            rows="2"
                            placeholder="Tulis pertanyaan…"
                            class="flex-1 min-h-10 max-h-32 [&>textarea]:max-h-32 [&>textarea]:min-h-10 [&>textarea]:resize-none"
                            :disabled="chatBusy"
                            @keydown.enter.exact.prevent="sendChat"
                        />
                        <AppIconButton v-if="chatBusy" name="close" size="lg" tone="secondary" filled type="button" aria-label="Batal" @click="cancelChat" />
                        <AppIconButton v-else name="send" size="lg" type="submit" aria-label="Kirim" :disabled="!chatInput.trim()" />
                    </form>
                </AppCard>
            </div>

            <!-- ============= ACTIVITY TAB ============= -->
            <div v-else-if="activeTab === 'activity'" class="space-y-6">
                <AppCard>
                    <header class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <h2 class="text-lg font-medium text-primary">Percakapan Terbaru</h2>
                        <AppButton type="button" variant="secondary" size="compact" icon="refresh" :loading="conversations.loading" @click="fetchConversations">
                            Refresh
                        </AppButton>
                    </header>
                    <div v-if="conversations.loading" class="rounded-xl bg-surface-container-lowest px-4 py-8 text-center text-sm text-on-surface-variant">Memuat…</div>
                    <template v-else>
                        <SmartDataTable
                            :key="`conv-${conversations.items.length}`"
                            :rows="conversations.items"
                            :columns="conversationTableColumns"
                            :pagination="tablePagination(conversations.items)"
                            url="/admin/ai-assistant"
                            search-label="Cari percakapan"
                            search-placeholder="Cari channel…"
                            empty-title="Belum ada percakapan"
                            empty-description="Percakapan tenant akan muncul di sini."
                        >
                            <template #cell-channel="{ row }"><AppBadge tone="neutral">{{ row.channel || 'web' }}</AppBadge></template>
                            <template #cell-messages_count="{ row }">{{ row.messages_count ?? '—' }}</template>
                            <template #cell-started_at="{ row }">{{ formatDate(row.started_at) }}</template>
                            <template #cell-last_activity_at="{ row }">{{ formatDate(row.last_activity_at) }}</template>
                        </SmartDataTable>
                    </template>
                </AppCard>

                <AppCard>
                    <header class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <h2 class="text-lg font-medium text-primary">Audit Log</h2>
                        <AppButton type="button" variant="secondary" size="compact" icon="refresh" :loading="auditLogs.loading" @click="fetchAuditLogs">
                            Refresh
                        </AppButton>
                    </header>
                    <div v-if="auditLogs.loading" class="rounded-xl bg-surface-container-lowest px-4 py-8 text-center text-sm text-on-surface-variant">Memuat…</div>
                    <template v-else>
                        <SmartDataTable
                            :key="`audit-${auditLogs.items.length}`"
                            :rows="auditLogs.items"
                            :columns="auditTableColumns"
                            :pagination="tablePagination(auditLogs.items)"
                            url="/admin/ai-assistant"
                            search-label="Cari audit log"
                            search-placeholder="Cari tool atau aksi…"
                            empty-title="Belum ada audit log"
                            empty-description="Eksekusi tool akan tercatat di sini."
                        >
                            <template #cell-created_at="{ row }">{{ formatTime(row.created_at) }}</template>
                            <template #cell-actor="{ row }">{{ row.actor ?? row.user_id ?? '—' }}</template>
                            <template #cell-action="{ row }">
                                <AppBadge :tone="row.action.includes('failed') || row.action.includes('error') ? 'error' : row.action.includes('executed') ? 'success' : 'neutral'">
                                    {{ row.action }}
                                </AppBadge>
                            </template>
                            <template #cell-entity="{ row }">{{ row.entity_type ?? '—' }} #{{ row.entity_id?.slice(0, 8) ?? '—' }}</template>
                        </SmartDataTable>
                    </template>
                </AppCard>
            </div>

            <!-- Tool detail modal -->
            <AppModal v-if="toolModal.tool" v-model="toolModal.open" :title="toolModal.tool.name" size="lg">
                <div class="space-y-4">
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Description</p>
                        <p class="mt-1 text-sm">{{ toolModal.tool.description }}</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Registry</p>
                            <p class="mt-1"><AppBadge :tone="toolModal.tool.is_registered ? 'success' : 'warning'">{{ toolModal.tool.is_registered ? 'Terdaftar' : 'Tertinggal' }}</AppBadge></p>
                        </div>
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Konfirmasi</p>
                            <p class="mt-1"><AppBadge :tone="toolModal.tool.requires_confirmation ? 'warning' : 'neutral'">{{ toolModal.tool.requires_confirmation ? 'Wajib konfirmasi' : 'Otomatis' }}</AppBadge></p>
                        </div>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">JSON Schema</p>
                        <pre class="mt-2 max-h-80 overflow-auto rounded-xl border border-outline-variant bg-surface-container-lowest p-3 font-mono text-xs">{{ JSON.stringify(toolModal.tool.json_schema, null, 2) }}</pre>
                    </div>
                </div>
                <template #footer>
                    <AppButton @click="toolModal.open = false">Tutup</AppButton>
                </template>
            </AppModal>

            <!-- Document detail modal -->
            <AppModal v-if="docModal.doc" v-model="docModal.open" :title="docModal.doc.title" size="lg">
                <div class="space-y-4">
                    <div class="grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Format</p>
                            <p class="mt-1 font-mono">{{ docModal.doc.format }}</p>
                        </div>
                    </div>
                    <div>
                        <p class="text-xs font-medium uppercase tracking-wider text-on-surface-variant">Chunks ({{ docModal.doc.chunks.length }})</p>
                        <div class="mt-2 max-h-96 space-y-2 overflow-y-auto rounded-xl border border-outline-variant bg-surface-container-lowest p-3">
                            <div v-for="chunk in docModal.doc.chunks" :key="chunk.id" class="rounded-lg border border-outline-variant bg-surface p-3">
                                <div class="flex items-center justify-between text-xs text-on-surface-variant">
                                    <span>Chunk #{{ chunk.chunk_index }}</span>
                                    <AppBadge :tone="chunk.has_embedding ? 'success' : 'warning'">{{ chunk.has_embedding ? 'Embedded' : 'Pending' }}</AppBadge>
                                </div>
                                <p class="mt-2 whitespace-pre-wrap text-xs">{{ chunk.chunk_text }}</p>
                            </div>
                        </div>
                    </div>
                </div>
                <template #footer>
                    <AppButton @click="docModal.open = false">Tutup</AppButton>
                </template>
            </AppModal>

            <!-- Artifact modal -->
            <ArtifactModal :block="activeArtifactTest" @close="activeArtifactTest = null" />

            <!-- Toast -->
            <Transition name="fade">
                <div v-if="toast" class="fixed bottom-6 right-6 z-50 max-w-sm rounded-xl border p-4 shadow-lg"
                    :class="toast.tone === 'error' ? 'border-error/30 bg-error-container text-error' : 'border-secondary/30 bg-secondary-container text-secondary'">
                    <p class="text-sm font-medium">{{ toast.message }}</p>
                </div>
            </Transition>
        </div>
    </AdminLayout>
</template>

<style scoped>
.fade-enter-active, .fade-leave-active { transition: opacity 200ms ease; }
.fade-enter-from, .fade-leave-to { opacity: 0; }
</style>
