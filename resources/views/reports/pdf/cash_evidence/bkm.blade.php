@php
    use App\Domain\Accounting\Services\Reports\DocumentKindClassifier;
@endphp
@include('reports.pdf.cash_evidence._document', ['kind' => DocumentKindClassifier::KIND_BKM])
