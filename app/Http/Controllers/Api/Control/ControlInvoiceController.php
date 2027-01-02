<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Control;

use App\Http\Requests\Control\StoreInvoiceApiRequest;
use App\Models\Platform\Invoice;
use App\Models\Platform\InvoicePayment;
use App\Models\Platform\Tenant;
use App\Services\Billing\InvoicePaymentService;
use App\Services\Billing\InvoiceService;
use App\Services\Control\ControlApiPresenter;
use App\Services\Control\ControlAuditLogger;
use App\Services\Control\ControlTenantResolver;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class ControlInvoiceController
{
    public function __construct(
        private InvoiceService $invoices,
        private InvoicePaymentService $payments,
        private ControlApiPresenter $presenter,
        private ControlAuditLogger $audit,
        private ControlTenantResolver $tenants,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Invoice::query()->with(['tenant']);

        $tenantReference = $request->query('tenant')
            ?? $request->query('tenant_code')
            ?? $request->query('tenant_id');

        if ($tenantReference !== null && $tenantReference !== '') {
            $tenant = $this->tenants->find($tenantReference);
            if ($tenant === null) {
                return $this->presenter->error('TENANT_NOT_FOUND', 'Tenant tidak ditemukan.', 404);
            }

            $query->where('tenant_id', (int) $tenant->row_id);
        }

        $status = trim((string) $request->query('status', ''));
        if ($status !== '') {
            $statuses = array_values(array_filter(array_map('trim', explode(',', $status))));
            if ($statuses !== []) {
                $query->whereIn('status', $statuses);
            }
        }

        $purpose = trim((string) $request->query('purpose', ''));
        if ($purpose !== '') {
            $query->whereIn('purpose', array_values(array_unique([
                $purpose,
                Invoice::canonicalPurpose($purpose),
            ])));
        }

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($inner) use ($search): void {
                $inner->where('number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('tenant', function ($tenantQuery) use ($search): void {
                        $tenantQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        $dateFrom = $request->query('date_from', $request->query('from'));
        if (is_string($dateFrom) && trim($dateFrom) !== '') {
            $query->whereDate('created_at', '>=', trim($dateFrom));
        }

        $dateTo = $request->query('date_to', $request->query('to'));
        if (is_string($dateTo) && trim($dateTo) !== '') {
            $query->whereDate('created_at', '<=', trim($dateTo));
        }

        $sort = (string) $request->query('sort', 'row_id');
        if (! in_array($sort, ['row_id', 'number', 'status', 'amount', 'due_at', 'issued_at', 'created_at'], true)) {
            $sort = 'row_id';
        }

        $direction = strtolower((string) $request->query('direction', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $direction);

        $generatedAt = now()->toIso8601String();

        if ($request->filled('per_page') || $request->filled('page')) {
            $perPage = min(100, max(1, (int) $request->query('per_page', 25)));
            $paginator = $query->paginate($perPage);
            $rows = collect($paginator->items())
                ->map(fn (Invoice $invoice): array => $this->presenter->invoiceSummary($invoice))
                ->values()
                ->all();

            return $this->presenter->success($rows, null, 200, [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'count' => count($rows),
                'generated_at' => $generatedAt,
            ]);
        }

        $rows = $query->get()
            ->map(fn (Invoice $invoice): array => $this->presenter->invoiceSummary($invoice))
            ->values()
            ->all();

        return $this->presenter->success($rows, null, 200, [
            'total' => count($rows),
            'count' => count($rows),
            'generated_at' => $generatedAt,
        ]);
    }

    public function show(string $invoice): JsonResponse
    {
        $resolved = $this->resolveInvoice($invoice);
        if ($resolved === null) {
            return $this->invoiceNotFound();
        }

        return $this->presenter->success(
            $this->presenter->invoiceDetail($this->loadInvoice((int) $resolved->row_id)),
        );
    }

    public function store(StoreInvoiceApiRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $tenant = $this->tenants->find($validated['tenant_id']);

        if ($tenant === null) {
            return $this->presenter->error('TENANT_NOT_FOUND', 'Tenant tidak ditemukan.', 404);
        }

        $invoice = $this->createWithUniqueNumber($tenant, $validated);
        $fresh = $this->loadInvoice((int) $invoice->row_id);

        $this->audit->record(
            'invoice.create',
            $tenant,
            Invoice::class,
            (int) $fresh->row_id,
            sprintf('Invoice [%s] dibuat melalui Control API.', (string) $fresh->number),
            [
                'invoice_number' => (string) $fresh->number,
                'purpose' => (string) $fresh->purpose,
                'status' => (string) $fresh->status,
                'amount' => (string) $fresh->amount,
                'currency' => (string) $fresh->currency,
                'blocks_access' => (bool) $fresh->blocks_access,
            ],
        );

        return $this->presenter->success(
            $this->presenter->invoiceDetail($fresh),
            'Invoice dibuat.',
            201,
        );
    }

    public function storePayment(Request $request, string $invoice): JsonResponse
    {
        $resolved = $this->resolveInvoice($invoice);
        if ($resolved === null) {
            return $this->invoiceNotFound();
        }

        $input = $request->all();
        $reference = $input['reference'] ?? null;
        if (! is_string($reference) || trim($reference) === '') {
            $fallback = $input['idempotency_key'] ?? $request->header('Idempotency-Key');
            if (is_string($fallback) && trim($fallback) !== '') {
                $reference = $fallback;
            }
        }
        $input['reference'] = is_string($reference) ? trim($reference) : $reference;

        $validator = Validator::make($input, [
            'amount' => ['required', 'numeric', 'min:0.01'],
            'paid_at' => ['nullable', 'date'],
            'reference' => ['required', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'amount.required' => 'Nominal pembayaran wajib diisi.',
            'amount.numeric' => 'Nominal pembayaran harus berupa angka.',
            'amount.min' => 'Nominal pembayaran harus lebih dari 0.',
            'reference.required' => 'Referensi pembayaran (idempotency key) wajib diisi.',
            'reference.max' => 'Referensi pembayaran maksimal 150 karakter.',
        ]);

        if ($validator->fails()) {
            return $this->presenter->error(
                'CONTROL_VALIDATION_FAILED',
                'Data pembayaran tidak valid.',
                422,
                $validator->errors()->toArray(),
            );
        }

        try {
            $payment = $this->payments->recordManual($resolved, $validator->validated(), null, true);
        } catch (ConflictHttpException $e) {
            return $this->presenter->error(
                'PAYMENT_IDEMPOTENCY_CONFLICT',
                $e->getMessage() !== '' ? $e->getMessage() : 'Referensi pembayaran sudah digunakan dengan data berbeda.',
                409,
            );
        } catch (RuntimeException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }

            if ((int) $e->getCode() === 409) {
                return $this->presenter->error('INVOICE_NOT_PAYABLE', $e->getMessage(), 409);
            }

            if (str_contains($e->getMessage(), 'melebihi sisa tagihan')) {
                return $this->presenter->error('PAYMENT_EXCEEDS_REMAINING', $e->getMessage(), 422);
            }

            return $this->presenter->error('PAYMENT_REJECTED', $e->getMessage(), 422);
        }

        $created = (bool) $payment->wasRecentlyCreated;
        $fresh = $this->loadInvoice((int) $resolved->row_id);
        $tenant = $fresh->tenant ?? $resolved->tenant;

        if ($created) {
            $this->audit->record(
                'invoice.payment',
                $tenant,
                InvoicePayment::class,
                (int) $payment->row_id,
                sprintf('Pembayaran manual untuk invoice [%s] dicatat melalui Control API.', (string) $fresh->number),
                [
                    'payment_id' => (int) $payment->row_id,
                    'invoice_id' => (int) $fresh->row_id,
                    'invoice_number' => (string) $fresh->number,
                    'amount' => (string) $payment->amount,
                    'reference' => $payment->reference,
                    'method' => (string) $payment->method,
                    'invoice_status' => (string) $fresh->status,
                    'amount_paid' => (string) $fresh->amount_paid,
                ],
            );
        }

        $data = $this->presenter->payment($payment);
        $data['invoice'] = $this->presenter->invoiceSummary($fresh);

        return $this->presenter->success(
            $data,
            $created ? 'Pembayaran dicatat.' : 'Pembayaran idempoten dikembalikan.',
            $created ? 201 : 200,
            ['idempotent_replay' => ! $created],
        );
    }

    public function void(Request $request, string $invoice): JsonResponse
    {
        $resolved = $this->resolveInvoice($invoice);
        if ($resolved === null) {
            return $this->invoiceNotFound();
        }

        $validator = Validator::make($request->only(['reason']), [
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return $this->presenter->error(
                'CONTROL_VALIDATION_FAILED',
                'Data pembatalan tidak valid.',
                422,
                $validator->errors()->toArray(),
            );
        }

        try {
            $voided = DB::connection('platform')->transaction(function () use ($resolved): bool {
                $locked = Invoice::query()->lockForUpdate()->find((int) $resolved->row_id);
                if ($locked === null) {
                    return false;
                }

                $this->invoices->void($locked);

                return true;
            });
        } catch (RuntimeException $e) {
            if ($e instanceof QueryException) {
                throw $e;
            }

            return $this->presenter->error(
                'INVOICE_NOT_VOIDABLE',
                $e->getMessage(),
                409,
            );
        }

        if (! $voided) {
            return $this->invoiceNotFound();
        }

        $fresh = $this->loadInvoice((int) $resolved->row_id);
        $tenant = $fresh->tenant ?? $resolved->tenant;
        $reason = $validator->validated()['reason'] ?? null;

        $this->audit->record(
            'invoice.void',
            $tenant,
            Invoice::class,
            (int) $fresh->row_id,
            sprintf('Invoice [%s] dibatalkan melalui Control API.', (string) $fresh->number),
            [
                'invoice_number' => (string) $fresh->number,
                'amount' => (string) $fresh->amount,
                'reason' => $reason,
            ],
        );

        return $this->presenter->success(
            $this->presenter->invoiceDetail($fresh),
            'Invoice dibatalkan.',
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function createWithUniqueNumber(Tenant $tenant, array $data): Invoice
    {
        $attempts = 0;

        while (true) {
            try {
                return $this->invoices->create($tenant, $data, null);
            } catch (UniqueConstraintViolationException $e) {
                if (++$attempts >= 5) {
                    throw $e;
                }
            }
        }
    }

    private function resolveInvoice(string $reference): ?Invoice
    {
        $value = trim($reference);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            $invoice = Invoice::query()->where('row_id', (int) $value)->first();
            if ($invoice !== null) {
                return $invoice;
            }
        }

        return Invoice::query()->where('public_id', $value)->first()
            ?? Invoice::query()->where('number', $value)->first();
    }

    private function loadInvoice(int $invoiceId): Invoice
    {
        return Invoice::query()
            ->with([
                'tenant',
                'items',
                'payments' => fn ($query) => $query->latest('row_id'),
            ])
            ->findOrFail($invoiceId);
    }

    private function invoiceNotFound(): JsonResponse
    {
        return $this->presenter->error('INVOICE_NOT_FOUND', 'Invoice tidak ditemukan.', 404);
    }
}
