<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Domain\Access\Services\PermissionChecker;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\Reports\CashEvidenceService;
use App\Domain\Accounting\Services\Reports\DocumentKindClassifier;
use App\Models\User;
use App\Support\ReportPdf;
use App\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Cetak Bukti Kas (BKM/BKK/BM) dari sebuah `JournalEntry` modern.
 *
 * - GET /accounting/journals/{entry}/cash-evidence/{kind} -> PDF bukti sesuai kind (BKM/BKK/BM)
 *   - kind opsional; bila kosong, kind ditentukan otomatis dari heuristic debit/kredit
 * - GET /accounting/journals/{entry}/cash-evidence-kind -> JSON { kind } (untuk UI)
 */
final class CashEvidenceController
{
    private const CASH_EVIDENCE_PAPER = [0, 0, 396.85, 255.12];

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly CashEvidenceService $service,
        private readonly DocumentKindClassifier $classifier,
        private readonly ReportPdf $pdf,
        private readonly TenantContext $tenantContext,
    ) {}

    public function kind(JournalEntry $entry): JsonResponse
    {
        $this->denyAccess();

        $entry->loadMissing(['lines.account']);

        $debitCode = (string) ($entry->lines->firstWhere('debit', '>', 0)?->account?->code ?? '');
        $creditCode = (string) ($entry->lines->firstWhere('credit', '>', 0)?->account?->code ?? '');

        return response()->json([
            'kind' => $this->classifier->classify($debitCode, $creditCode),
            'row_id' => (int) $entry->row_id,
            'id' => (int) $entry->id,
        ]);
    }

    public function document(
        Request $request,
        JournalEntry $entry,
        ?string $kind = null,
    ): Response|StreamedResponse {
        $this->denyAccess();

        if ($kind !== null) {
            $kind = strtoupper((string) $kind);
            if (! in_array($kind, [DocumentKindClassifier::KIND_BKM, DocumentKindClassifier::KIND_BKK, DocumentKindClassifier::KIND_BM], true)) {
                abort(422, 'Tipe bukti kas tidak dikenal: '.$kind);
            }
        }

        try {
            $payload = $this->service->build($entry);
        } catch (DomainException $e) {
            abort(422, $e->getMessage());
        }

        // Override kind jika dipaksa via URL (?kind=BKK atau /cash-evidence/BKK)
        if ($kind !== null) {
            $payload['kind'] = $kind;
            $payload['document'] = [
                'key' => strtolower($kind),
                'label' => match ($kind) {
                    DocumentKindClassifier::KIND_BKM => 'Bukti Kas Masuk',
                    DocumentKindClassifier::KIND_BKK => 'Bukti Kas Keluar',
                    default => 'Bukti Memorial',
                },
                'kind' => $kind,
            ];
        }

        return $this->pdf->stream(
            'reports.pdf.cash_evidence.'.strtolower($payload['kind']),
            $payload,
            strtolower($payload['kind']).'-jurnal-'.$payload['entry']['id'].'.pdf',
            'landscape',
            self::CASH_EVIDENCE_PAPER,
        );
    }

    public function documentBatch(Request $request): Response|StreamedResponse
    {
        $this->denyAccess();

        $data = $request->validate([
            'row_ids' => ['required', 'array', 'min:1', 'max:50'],
            'row_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $rowIds = array_values(array_map('intval', $data['row_ids']));
        $entries = JournalEntry::query()
            ->where('tenant_id', $this->tenantContext->id())
            ->whereIn('row_id', $rowIds)
            ->get()
            ->keyBy(static fn (JournalEntry $entry): int => (int) $entry->row_id);

        if ($entries->count() !== count($rowIds)) {
            abort(422, 'Sebagian jurnal tidak ditemukan pada tenant aktif.');
        }

        $style = null;
        $pages = [];
        $lastIndex = count($rowIds) - 1;

        foreach ($rowIds as $index => $rowId) {
            /** @var JournalEntry $entry */
            $entry = $entries->get($rowId);

            try {
                $payload = $this->service->build($entry);
            } catch (DomainException $e) {
                abort(422, 'Jurnal #'.$entry->id.': '.$e->getMessage());
            }

            $html = view('reports.pdf.cash_evidence.'.strtolower($payload['kind']), $payload)->render();

            if (! preg_match('~<style>(.*?)</style>~is', $html, $styleMatch)) {
                abort(500, 'Gaya bukti kas tidak ditemukan.');
            }
            if (! preg_match('~<body[^>]*>(.*?)</body>~is', $html, $bodyMatch)) {
                abort(500, 'Isi bukti kas tidak ditemukan.');
            }

            $style ??= $styleMatch[1];
            $pages[] = '<div style="padding: 20px;'.($index === $lastIndex ? '' : ' page-break-after: always;').'">'.$bodyMatch[1].'</div>';
        }

        $combined = '<!DOCTYPE html><html lang="id"><head><meta charset="UTF-8">'
            .'<title>Bukti Kas Jurnal Terpilih</title><style>'.$style.'</style></head><body style="padding: 0;">'
            .implode('', $pages).'</body></html>';

        $pdf = Pdf::loadHTML($combined)->setPaper(self::CASH_EVIDENCE_PAPER, 'landscape');
        $filename = 'bukti-kas-jurnal-'.count($rowIds).'.pdf';

        if ($request->boolean('download') || $request->query('download') === '1') {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    private function denyAccess(): void
    {
        /** @var User|null $user */
        $user = request()->user();
        $this->permissions->denyUnless($user, 'journals.view');
    }
}
