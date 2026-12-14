# Integrasi Asisten AI SIDBM Next

Status: **aktif** — implementasi memakai paket `enpii/assistant` in-process, bukan orchestrator terpisah.

## Arsitektur

- `composer.json` mereferensikan paket `enpii/assistant` (`vendor/enpii/assistant`).
- `app/Providers/AppServiceProvider.php` mem-bind `TenantResolver`/`SessionResolver` dan mendaftarkan tool handler di `ToolRegistry`.
- Widget utama: `resources/js/Components/AssistantWidget.vue` memanggil rute `/assistant/*`, bukan endpoint orchestrator.
- Tool domain: `app/Domain/Assistant/Services/AssistantToolService.php`.

### Alur widget

```text
User login SIDBM
  → GET /assistant/persona
  → POST /assistant/chat + SSE
  → tool lokal
  → POST /assistant/confirmations/{execution_id} (bila write tool)
```

`external_user_id` = `users.row_id` (platform).

## Konfigurasi aktif

```env
OPENAI_BASE_URL=https://ai-omni.enpiistudio.com/v1
OPENAI_API_KEY=
LLM_MODEL=antigravity/gemini-3.5-flash-low
LLM_TIMEOUT=120
EMBEDDING_BASE_URL=http://ollama:11434/v1
EMBEDDING_API_KEY=ollama
EMBEDDING_MODEL=nomic-embed-text
EMBEDDING_TIMEOUT=120
EMBEDDING_DIM=768
RAG_DB_CONNECTION=pgsql
RAG_DB_DATABASE=assistant
ASSISTANT_WIDGET_ENABLED=true
ASSISTANT_REGISTER_NATIVE_ROUTES=false
```

Jangan mengisi nilai API key di dokumentasi atau commit; gunakan vault/deployment secret.

## Tool aktif

| Tool | Permission | Write |
|---|---|---|
| `search_members` | `members.view` | no |
| `search_groups` | `groups.view` | no |
| `groups_with_loans` | `groups.view` | no |
| `search_loans` | `loans.view` | no |
| `get_loan` | `loans.view` | no |
| `list_accounts` | `journals.view` | no |
| `search_journals` | `journals.view` | no |
| `search_assets` | `assets.view` | no |
| `get_asset` | `assets.view` | no |
| `list_due_billing` | `messages.send` | no |
| `create_journal_entry` | `journals.create` | yes |
| `reverse_journal` | `journals.create` | yes |
| `record_installment` | `installments.record` | yes |
| `send_billing_notices` | `messages.send` | yes |
| `download_report` | `reports.view` | no |
| `simulate_loan` | `loans.view` | no |

Write tool default `preview: true` dan hanya dieksekusi setelah `confirm: true`. Payload standar preview memuat `summary`, `plan`, `warnings`, `options`, dan `proposed_params`.

## Callback tool server-to-server

Rute:

```http
POST /api/assistant/tools
POST /api/assistant/tools/{tool}
```

Middleware: `orchestrator.signature`, `tenant`, `assistant.actor`, `feature:ai`. `external_user_id` wajib aktif dan berada di tenant yang sama.

### HMAC

```text
key  = sha256(config('assistant.shared_secret'))
sig  = HMAC-SHA256(ts + '.' + rawBody, key)

X-Orchestrator-Signature
X-Orchestrator-Timestamp   (ms)
X-Orchestrator-Key-Hash    (optional = key hash)
X-Tenant-Code              (optional)
```

Alias `X-Assistant-*` masih diterima. Middleware memeriksa `ctype_digit(ts)`, skew maksimum `config('assistant.signature_max_skew_ms', 300000)`, lalu membandingkan signature dengan `hash_equals`.

## SSE event widget

`conversation`, `text`, `tool_progress`, `tool_use`, `tool_result`, `confirmation_required`, `error`, `result`.

## Keamanan

- Secret LLM hanya di server; browser memakai session autentikasi aplikasi.
- Tool dieksekusi sebagai actor yang sudah tervalidasi.
- Akses diawasi oleh `feature:ai` dan permission tool.

## Referensi cepat

- Tool handler: `app/Assistant/Handlers/*.php`
- Route tool: `routes/api.php`
- Widget: `resources/js/Components/AssistantWidget.vue`
