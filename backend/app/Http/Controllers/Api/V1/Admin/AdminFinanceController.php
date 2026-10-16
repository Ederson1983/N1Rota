<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Queries\CommercialReports;
use App\Domain\Billing\Reconciliation;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Financeiro SaaS (receita da NISSITECH com assinaturas): cobranças por
 * situação, estornos, receita por plano e por mês, transações com o
 * identificador do provedor e eventos com problema. Nunca os lançamentos
 * financeiros dos motoristas.
 */
final class AdminFinanceController extends Controller
{
    use AdminRequests;

    public function __invoke(Request $request, CommercialReports $reports, AdminAudit $audit, Reconciliation $reconciliation): JsonResponse
    {
        $filters = $this->periodFilters($request, ['pending', 'succeeded', 'failed', 'refunded']);
        $page = max(1, min(10000, (int) $request->query('page', '1')));
        $finance = $reports->finance($filters, $page);
        $transactions = $finance['transactions'];

        $audit->record($this->admin($request), 'admin.finance_viewed', details: ['simulated' => $filters['simulated']]);

        return response()->json([
            'data' => [
                'filters' => [...$this->periodPayload($filters), 'status' => $filters['status']],
                ...$finance,
                'transactions' => $transactions->items(),
                // Divergências entre assinaturas, cobranças e eventos (só aponta; não corrige).
                'reconciliation' => $reconciliation->run($filters['simulated']),
            ],
            'meta' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }
}
