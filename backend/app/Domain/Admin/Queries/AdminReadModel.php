<?php

namespace App\Domain\Admin\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Leitura comercial entre tenants para o painel. Passa somente pelas funções
 * SECURITY DEFINER do schema admin: as tabelas de tenant seguem sob RLS e
 * nenhuma tabela financeira é consultada.
 */
final class AdminReadModel
{
    public const PER_PAGE = 20;

    /**
     * @param  array{search?: string|null, status?: string|null, subscription?: string|null, origin?: string|null, plan?: string|null}  $filters
     * @return LengthAwarePaginator<int, object>
     */
    public function accounts(array $filters, int $page): LengthAwarePaginator
    {
        $search = filled($filters['search'] ?? null) ? '%'.addcslashes((string) $filters['search'], '\\%_').'%' : null;

        $rows = DB::select(
            'select * from admin.list_customers(?, ?, ?, ?, ?, ?, ?)',
            [$search, $filters['status'] ?? null, $filters['subscription'] ?? null, $filters['origin'] ?? null, $filters['plan'] ?? null,
                self::PER_PAGE, ($page - 1) * self::PER_PAGE],
        );

        return new LengthAwarePaginator($rows, (int) ($rows[0]->total_count ?? 0), self::PER_PAGE, $page);
    }

    public function account(string $userId): ?object
    {
        return DB::selectOne('select * from admin.list_customers(null, null, null, null, null, 1, 0, ?)', [$userId]);
    }

    /** Telefone (E.164) e última atividade do titular; só na ficha da conta. */
    public function contact(string $userId): ?object
    {
        return DB::selectOne('select * from admin.account_contact(?)', [$userId]);
    }

    /**
     * Motoristas distintos com atividade autenticada: nos últimos 5 minutos
     * ("agora", não é presença em tempo real) e desde 00h de Brasília ("hoje").
     *
     * @return array{active_now: int, active_today: int}
     */
    public function driverActivity(CarbonImmutable $now): array
    {
        $row = DB::selectOne('select * from admin.driver_activity(?::timestamptz)', [$now->format('Y-m-d H:i:s.uP')]);

        return ['active_now' => (int) ($row->active_now ?? 0), 'active_today' => (int) ($row->active_today ?? 0)];
    }

    /** @return list<object> pedidos de privacidade (sem token, IP ou conteúdo) */
    public function privacyRequests(string $userId): array
    {
        return DB::select('select * from admin.account_privacy_requests(?)', [$userId]);
    }

    /** @return list<object> */
    public function subscriptionHistory(string $tenantId): array
    {
        return DB::select('select * from admin.subscription_history(?)', [$tenantId]);
    }

    /** @return array<string, mixed> */
    public function indicators(CarbonImmutable $since): array
    {
        return json_decode((string) DB::scalar('select admin.billing_indicators(?)', [$since]), true);
    }
}
