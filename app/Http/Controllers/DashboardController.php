<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Dashboard\Services\DashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DashboardController
{
    public function __construct(
        private readonly DashboardService $dashboard,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $membership = $user?->memberships()
            ->with('tenant')
            ->where('status', 'active')
            ->orderBy('row_id')
            ->first();

        $dueDate = $request->date('due_date');
        $payload = $this->dashboard->build($dueDate ? CarbonImmutable::instance($dueDate) : null);

        return Inertia::render('Dashboard', [
            'unitName' => $membership?->tenant?->name ?? $payload['unit_name'],
            'as_of' => $payload['as_of'],
            'legacy_cards' => $payload['legacy_cards'],
            'installment_today' => $payload['installment_today'],
            'kpi_details' => $payload['kpi_details'],
            'tagihan_due_date' => $payload['tagihan_due_date'],
            'income_expense_trend' => $payload['income_expense_trend'],
            'recent_journals' => $payload['recent_journals'],
            'counts' => $payload['counts'],
        ]);
    }
}
