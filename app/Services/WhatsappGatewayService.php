<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Features\Services\FeatureAccessService;
use App\Domain\Notifications\Contracts\QuotaChecker;
use App\Domain\Notifications\Models\WhatsappInstance;
use App\Domain\Notifications\Models\WhatsappMessage;
use App\Tenancy\TenantContext;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * WA Gateway API client for n8n webhook proxy -> Evolution API.
 * Supports multi-instance per tenant with rotation / load-balancing.
 *
 * @see F:\Workspace\laragon\www\sidbm\WA-GATEWAY-API.md
 */
final class WhatsappGatewayService
{
    private const KEY_ENABLED = 'whatsapp.is_enabled';

    private const KEY_PHONE = 'whatsapp.pairing_phone';

    private const KEY_ROTATION = 'whatsapp.rotation_mode'; // 'round_robin' | 'default_only'

    private const KEY_LAST_ROTATION_ID = 'whatsapp.last_rotated_instance_id';

    public function __construct(
        private TenantSettingService $settings,
        private TenantContext $context,
        private HttpFactory $http,
        private QuotaChecker $quota,
        private ?FeatureAccessService $features = null,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) $this->settings->get(self::KEY_ENABLED, false);
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->apiKey() !== '';
    }

    /** Rotates across active instances or always uses the default instance. */
    public function getRotationMode(): string
    {
        return (string) ($this->settings->get(self::KEY_ROTATION, 'round_robin') ?: 'round_robin');
    }

    public function setRotationMode(string $mode): void
    {
        $this->settings->set(self::KEY_ROTATION, in_array($mode, ['round_robin', 'default_only'], true) ? $mode : 'round_robin');
    }

    public function getInstance(): string
    {
        $prefix = (string) config('services.wa_gateway.instance_prefix', 'app-sidbm');
        if (! str_starts_with($prefix, 'app-')) {
            $prefix = 'app-'.ltrim($prefix, '-');
        }
        $prefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'app-sidbm';

        $tenantId = $this->context->id();

        return $prefix.'-'.$tenantId;
    }

    public function buildInstanceName(string|int $suffix): string
    {
        $base = $this->getInstance();
        $cleanSuffix = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $suffix) ?: '1';

        return $base.'-'.$cleanSuffix;
    }

    public function getPairingPhone(): string
    {
        return (string) ($this->settings->get(self::KEY_PHONE, '') ?: '');
    }

    public function setPairingPhone(string $phone): void
    {
        $this->settings->set(self::KEY_PHONE, $this->normalizePhone($phone));
    }

    public function setEnabled(bool $enabled): void
    {
        $this->settings->set(self::KEY_ENABLED, $enabled, 'bool');
    }

    /**
     * Endpoint 1: Create Instance via n8n POST /create-instance
     *
     * @return array{success:bool,instance:string,qr:?string,pairingCode:?string,state:string,message:string}
     */
    public function createInstance(?string $lokasi = null, ?string $instanceName = null): array
    {
        $targetInstance = $instanceName ?: $this->getInstance();

        // Fail-closed: jumlah instance aktif tidak boleh melebihi kapasitas
        // efektif (base lisensi + add-on instance WhatsApp).
        $cap = $this->instanceCap();
        if ($cap !== null) {
            $active = $this->countTrackedInstances();

            if ($active >= $cap) {
                return [
                    'success' => false,
                    'instance' => $targetInstance,
                    'qr' => null,
                    'pairingCode' => null,
                    'state' => 'instance_limit_reached',
                    'message' => sprintf(
                        'Batas instance WhatsApp tercapai (%d/%d). Tambahkan add-on instance untuk menambah kapasitas.',
                        $active,
                        $cap,
                    ),
                ];
            }
        }

        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'instance' => $targetInstance,
                'qr' => null,
                'pairingCode' => null,
                'state' => 'unconfigured',
                'message' => 'WA_GATEWAY_BASE / WA_GATEWAY_API_KEY belum dikonfigurasi.',
            ];
        }

        $lokasiCode = $lokasi ?? (string) $this->context->id();

        try {
            $response = $this->request('post', '/create-instance', [
                'instance' => $targetInstance,
                'lokasi' => $lokasiCode,
            ]);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp createInstance failed', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'instance' => $targetInstance,
                'qr' => null,
                'pairingCode' => null,
                'state' => 'network_error',
                'message' => 'Gagal menghubungi server gateway: '.$e->getMessage(),
            ];
        }

        $payload = $response->json() ?? [];
        $qr = $payload['qr'] ?? $payload['instance']['qr'] ?? null;
        $state = $payload['state'] ?? $payload['instance']['status'] ?? ($response->successful() ? 'connecting' : 'failed');

        $this->updateInstanceStatusIfTracked($targetInstance, (string) $state);

        return [
            'success' => $response->successful() && (bool) ($payload['success'] ?? true),
            'instance' => $targetInstance,
            'qr' => is_string($qr) && $qr !== '' ? $qr : null,
            'pairingCode' => $payload['pairingCode'] ?? null,
            'state' => (string) $state,
            'message' => (string) ($payload['message'] ?? ($response->successful() ? 'Instance berhasil dibuat.' : 'Gagal membuat instance.')),
        ];
    }

    /**
     * Endpoint 2: Get Instance State via n8n GET /instance-state?instance=...
     *
     * @return array{success:bool,status:string,state:?string,qr:?string,instance:string,message:string,payload?:array<string,mixed>}
     */
    public function connectionState(?string $instanceName = null): array
    {
        $targetInstance = $instanceName ?: $this->getInstance();

        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'status' => 'unconfigured',
                'state' => null,
                'qr' => null,
                'instance' => $targetInstance,
                'message' => 'WA_GATEWAY_BASE / WA_GATEWAY_API_KEY belum diisi.',
            ];
        }

        try {
            $response = $this->request('get', '/instance-state', query: ['instance' => $targetInstance]);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp connectionState failed', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'status' => 'network_error',
                'state' => null,
                'qr' => null,
                'instance' => $targetInstance,
                'message' => 'Gagal menghubungi server: '.$e->getMessage(),
            ];
        }

        $payload = $response->json() ?? [];
        $state = $this->extractState($payload);
        $qr = $payload['qr'] ?? $payload['instance']['qr'] ?? null;

        if ($response->status() === 404) {
            $this->updateInstanceStatusIfTracked($targetInstance, 'close');

            return [
                'success' => true,
                'status' => 'missing',
                'state' => 'missing',
                'qr' => null,
                'instance' => $targetInstance,
                'message' => 'Instance belum dibuat. Klik "Buat Instance" untuk memulainya.',
                'payload' => is_array($payload) ? $payload : [],
            ];
        }

        if (! $response->successful()) {
            return [
                'success' => false,
                'status' => 'http_'.$response->status(),
                'state' => $state,
                'qr' => is_string($qr) ? $qr : null,
                'instance' => $targetInstance,
                'message' => 'Server gateway mengembalikan status '.$response->status().'.',
                'payload' => is_array($payload) ? $payload : [],
            ];
        }

        $open = in_array(strtolower((string) $state), ['open', 'connected'], true);
        $normalizedState = $open ? 'open' : ($state ?: 'connecting');
        $this->updateInstanceStatusIfTracked($targetInstance, $normalizedState);

        return [
            'success' => true,
            'status' => $open ? 'open' : 'connecting',
            'state' => $normalizedState,
            'qr' => $open ? null : (is_string($qr) ? $qr : null),
            'instance' => $targetInstance,
            'message' => $open ? 'WhatsApp terhubung.' : 'WhatsApp belum terhubung (scan QR).',
            'payload' => is_array($payload) ? $payload : [],
        ];
    }

    /**
     * Endpoint 3: Delete Instance via n8n DELETE /delete-instance?instance=...
     *
     * @return array{success:bool,deleted:bool,message:string}
     */
    public function deleteInstance(?string $instanceName = null): array
    {
        $targetInstance = $instanceName ?: $this->getInstance();

        if (! $this->isConfigured()) {
            return ['success' => false, 'deleted' => false, 'message' => 'Gateway belum dikonfigurasi.'];
        }

        try {
            $response = $this->request('delete', '/delete-instance', query: ['instance' => $targetInstance]);
            $payload = $response->json() ?? [];

            $this->updateInstanceStatusIfTracked($targetInstance, 'close');

            return [
                'success' => $response->successful(),
                'deleted' => $response->successful(),
                'message' => (string) ($payload['message'] ?? ($response->successful() ? 'Session WhatsApp berhasil dihapus.' : 'Gagal menghapus session.')),
            ];
        } catch (\Throwable $e) {
            Log::warning('WhatsApp deleteInstance failed', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'deleted' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Endpoint 4: Send Single Message via n8n POST /send-message
     *
     * @return array{success:bool,message:string,data?:mixed,instance?:string}
     */
    public function sendText(string $phone, string $message, ?string $instance = null): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'message' => 'WA_GATEWAY_BASE / WA_GATEWAY_API_KEY belum diisi di environment.'];
        }

        if (! $this->isEnabled()) {
            return ['success' => false, 'message' => 'WhatsApp gateway belum diaktifkan di pengaturan.'];
        }

        $normalized = $this->normalizePhone($phone);
        if ($normalized === '') {
            return ['success' => false, 'message' => 'Nomor penerima kosong/tidak valid.'];
        }

        $message = trim($message);
        if ($message === '') {
            return ['success' => false, 'message' => 'Isi pesan kosong.'];
        }

        $quota = $this->enforceQuota(1);
        if ($quota !== null) {
            $this->recordMessage($normalized, $message, WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, $quota['message']);

            return ['success' => false, 'message' => $quota['message']];
        }

        $targetInstance = $instance ?: $this->resolveActiveInstance();

        try {
            $response = $this->request('post', '/send-message', [
                'instance' => $targetInstance,
                'number' => $normalized,
                'text' => $message,
            ]);

            $payload = $response->json() ?? [];

            if ($response->successful() && ($payload['success'] ?? true)) {
                $this->recordMessage($normalized, $message, WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT, null, $targetInstance);

                return ['success' => true, 'message' => 'Pesan terkirim.', 'data' => $payload, 'instance' => $targetInstance];
            }

            Log::warning('WhatsApp sendText failed', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $errorMessage = (string) ($payload['message'] ?? 'Gagal mengirim pesan: HTTP '.$response->status());
            $this->recordMessage($normalized, $message, WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, $errorMessage, $targetInstance);

            return [
                'success' => false,
                'instance' => $targetInstance,
                'message' => $errorMessage,
            ];
        } catch (\Throwable $e) {
            Log::warning('WhatsApp sendText exception', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'error' => $e->getMessage(),
            ]);

            $this->recordMessage($normalized, $message, WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, $e->getMessage(), $targetInstance);

            return ['success' => false, 'instance' => $targetInstance, 'message' => 'Exception: '.$e->getMessage()];
        }
    }

    /**
     * Endpoint 5: Send Bulk Messages via n8n POST /send-messages
     *
     * @param  list<array{number:string,text:string}>  $messages
     * @return array{success:bool,count:int,message:string,instance?:string}
     */
    public function sendMessages(array $messages, ?string $instance = null): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'count' => 0, 'message' => 'Gateway WhatsApp belum dikonfigurasi.'];
        }

        if (! $this->isEnabled()) {
            return ['success' => false, 'count' => 0, 'message' => 'WhatsApp gateway belum diaktifkan.'];
        }

        $formatted = [];
        foreach ($messages as $item) {
            $num = $this->normalizePhone((string) ($item['number'] ?? ''));
            $txt = trim((string) ($item['text'] ?? ''));
            if ($num !== '' && $txt !== '') {
                $formatted[] = ['number' => $num, 'text' => $txt];
            }
        }

        if ($formatted === []) {
            return ['success' => false, 'count' => 0, 'message' => 'Daftar pesan kosong atau tidak valid.'];
        }

        $quota = $this->enforceQuota(count($formatted));
        if ($quota !== null) {
            foreach ($formatted as $item) {
                $this->recordMessage($item['number'], $item['text'], WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, $quota['message']);
            }

            return ['success' => false, 'count' => 0, 'message' => $quota['message']];
        }

        $targetInstance = $instance ?: $this->resolveActiveInstance();

        try {
            $response = $this->request('post', '/send-messages', [
                'instance' => $targetInstance,
                'messages' => $formatted,
            ]);

            $payload = $response->json() ?? [];

            if ($response->successful() && ($payload['success'] ?? true)) {
                foreach ($formatted as $item) {
                    $this->recordMessage($item['number'], $item['text'], WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_SENT, null, $targetInstance);
                }

                return [
                    'success' => true,
                    'count' => count($formatted),
                    'instance' => $targetInstance,
                    'message' => 'Berhasil mengirim '.count($formatted).' pesan.',
                ];
            }

            $errorMessage = (string) ($payload['message'] ?? 'Gagal mengirim pesan massal.');
            foreach ($formatted as $item) {
                $this->recordMessage($item['number'], $item['text'], WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, $errorMessage, $targetInstance);
            }

            return [
                'success' => false,
                'count' => 0,
                'instance' => $targetInstance,
                'message' => $errorMessage,
            ];
        } catch (\Throwable $e) {
            Log::warning('WhatsApp sendMessages exception', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'error' => $e->getMessage(),
            ]);

            foreach ($formatted as $item) {
                $this->recordMessage($item['number'], $item['text'], WhatsappMessage::TYPE_TEXT, WhatsappMessage::STATUS_FAILED, $e->getMessage(), $targetInstance);
            }

            return ['success' => false, 'count' => 0, 'instance' => $targetInstance, 'message' => $e->getMessage()];
        }
    }

    /**
     * Endpoint 6: Get History Messages via n8n GET /history-message?instance=...
     *
     * @return array<string, mixed>|list<mixed>
     */
    public function historyMessage(?string $instance = null): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'data' => [], 'message' => 'Gateway belum dikonfigurasi.'];
        }

        $targetInstance = $instance ?: $this->resolveActiveInstance();

        try {
            $response = $this->request('get', '/history-message', query: ['instance' => $targetInstance]);

            return $response->json() ?? ['success' => false, 'data' => []];
        } catch (\Throwable $e) {
            Log::warning('WhatsApp historyMessage exception', [
                'tenant_id' => $this->context->id(),
                'instance' => $targetInstance,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'data' => [], 'message' => $e->getMessage()];
        }
    }

    /**
     * Resolves the next instance according to rotation strategy (Round-robin or Default).
     */
    public function resolveActiveInstance(): string
    {
        if (! $this->context->isInitialized() || ! $this->instancesTableExists()) {
            return $this->getInstance();
        }

        $instances = WhatsappInstance::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('row_id')
            ->get();

        if ($instances->isEmpty()) {
            return $this->getInstance();
        }

        if ($this->getRotationMode() === 'default_only' || $instances->count() === 1) {
            $default = $instances->firstWhere('is_default', true) ?? $instances->first();

            return (string) ($default->instance_name ?: $this->getInstance());
        }

        // Round Robin rotation across active instances
        $connectedInstances = $instances->filter(fn ($i) => in_array(strtolower((string) $i->status), ['open', 'connected'], true));
        $pool = $connectedInstances->isNotEmpty() ? $connectedInstances : $instances;

        $lastId = (int) $this->settings->get(self::KEY_LAST_ROTATION_ID, 0);
        $next = $pool->first(fn ($i) => (int) $i->row_id > $lastId) ?? $pool->first();

        if ($next !== null) {
            $this->settings->set(self::KEY_LAST_ROTATION_ID, (int) $next->row_id, 'int');

            return (string) ($next->instance_name ?: $this->getInstance());
        }

        return $this->getInstance();
    }

    /**
     * Normalize to digits only; convert 08... -> 62...
     */
    public function normalizePhone(string $phone): string
    {
        return app(PhoneNormalizer::class)->normalize($phone);
    }

    /**
     * Cek kuota tenant sebelum melakukan request HTTP ke gateway.
     * Mengembalikan `['message' => string]` saat pengiriman ditolak, atau null saat diizinkan.
     *
     * @return array{message:string}|null
     */
    protected function enforceQuota(int $count): ?array
    {
        if (! $this->context->isInitialized()) {
            return null;
        }

        try {
            $result = $this->lookupQuota($count);
        } catch (\Throwable $e) {
            // Fail-closed: kuota adalah bundle berbayar. Jika lookup gagal, jangan
            // pernah jatuh ke "izinkan kirim" — tolak dengan pola yang sama seperti
            // penolakan kuota habis, supaya pemanggil menanganinya cara yang sama.
            $reason = 'Kuota WhatsApp tidak dapat dibaca; pengiriman ditahan. Silakan coba lagi atau hubungi administrator layanan.';

            Log::error('WhatsApp quota check failed; send blocked (fail-closed)', [
                'tenant_id' => $this->context->id(),
                'count' => $count,
                'error' => $e->getMessage(),
            ]);

            return ['message' => $reason];
        }

        if ($result['allowed']) {
            return null;
        }

        return ['message' => (string) ($result['reason'] ?? 'Kuota WhatsApp tidak mencukupi.')];
    }

    /**
     * Sumber lookup kuota untuk enforceQuota().
     *
     * Selalu memakai QuotaChecker yang diterima pada konstruktor, sehingga
     * test dapat menyuntikkan fake lewat seam yang sama dengan produksi.
     *
     * @return array{allowed:bool,reason:?string}
     */
    protected function lookupQuota(int $count): array
    {
        $result = $this->quota->canSend($this->context->id(), $count);

        if (! array_key_exists('allowed', $result) || ! is_bool($result['allowed'])) {
            throw new RuntimeException('WhatsApp quota lookup returned an invalid decision.');
        }

        return $result;
    }

    /**
     * Catat riwayat pesan WhatsApp ke tabel `whatsapp_messages`.
     */
    private function recordMessage(
        string $phone,
        string $content,
        string $type,
        string $status,
        ?string $error = null,
        ?string $instanceName = null,
    ): void {
        if (! $this->context->isInitialized()) {
            return;
        }

        try {
            $this->quota->recordMessage(
                $this->context->id(),
                $phone,
                $content,
                $type,
                $status,
                $error,
                $this->resolveInstanceRowId($instanceName),
            );
        } catch (\Throwable $e) {
            Log::warning('WhatsApp message history write failed', [
                'tenant_id' => $this->context->id(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function resolveInstanceRowId(?string $instanceName): ?int
    {
        if ($instanceName === null || $instanceName === '' || ! $this->instancesTableExists()) {
            return null;
        }

        try {
            $rowId = WhatsappInstance::query()
                ->where('instance_name', $instanceName)
                ->value('row_id');

            return $rowId !== null ? (int) $rowId : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Kapasitas instance efektif; null = tenant tanpa entitlement (tidak
     * diberi cap tambahan oleh billing — gerbang fitur menanganinya).
     */
    private function instanceCap(): ?int
    {
        if (! $this->context->isInitialized() || $this->features === null) {
            return null;
        }

        $capacity = $this->features->whatsappCapacity($this->context->id());

        if ($capacity['base_instance_limit'] <= 0 && $capacity['instance_addon_limit'] <= 0) {
            return null;
        }

        return $capacity['instance_limit'];
    }

    private function countTrackedInstances(): int
    {
        if (! $this->instancesTableExists()) {
            return 0;
        }

        try {
            return (int) WhatsappInstance::query()
                ->where(function ($query): void {
                    $query->where('is_active', true)->orWhereNull('is_active');
                })
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function updateInstanceStatusIfTracked(string $instanceName, string $status): void
    {
        if (! $this->context->isInitialized() || ! $this->instancesTableExists()) {
            return;
        }

        try {
            WhatsappInstance::query()
                ->where('instance_name', $instanceName)
                ->update(['status' => $status, 'updated_at' => now()]);
        } catch (\Throwable) {
            // ignore non-critical update failure
        }
    }

    private function instancesTableExists(): bool
    {
        try {
            return DB::connection('tenant')->getSchemaBuilder()->hasTable('whatsapp_instances');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     */
    private function request(string $method, string $path, ?array $body = null, array $query = []): Response
    {
        $url = $this->baseUrl().'/'.ltrim($path, '/');
        $apiKey = $this->apiKey();
        $basicToken = base64_encode($apiKey);

        $pending = $this->http
            ->withToken($basicToken, 'Basic')
            ->withHeaders([
                'Content-Type' => 'application/json',
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
            ])
            ->timeout($this->timeout())
            ->acceptJson();

        if ($query !== []) {
            $pending = $pending->withQueryParameters($query);
        }

        return match (strtolower($method)) {
            'get' => $pending->get($url),
            'post' => $pending->post($url, $body ?? []),
            'delete' => $pending->delete($url, $body ?? []),
            default => throw new RuntimeException('Unsupported HTTP method: '.$method),
        };
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.wa_gateway.base_url', ''), '/');
    }

    private function apiKey(): string
    {
        return (string) config('services.wa_gateway.api_key', '');
    }

    private function timeout(): int
    {
        return max(5, (int) config('services.wa_gateway.timeout', 15));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractState(array $payload): ?string
    {
        $candidates = [
            $payload['instance']['status'] ?? null,
            $payload['instance']['state'] ?? null,
            $payload['state'] ?? null,
            $payload['status'] ?? null,
            $payload['connectionStatus'] ?? null,
        ];

        foreach ($candidates as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
