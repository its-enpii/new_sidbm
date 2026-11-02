@php
    use App\Domain\Accounting\Services\Reports\DocumentKindClassifier;
    $kind = DocumentKindClassifier::KIND_BKM;
    view()->instance('__cash_evidence_kind', $kind);
@endphp
@include('reports.pdf.cash_evidence._document')
