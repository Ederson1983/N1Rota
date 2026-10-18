<?php

namespace App\Domain\Admin\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores do funil comercial para o painel Nissitech, calculados só a
 * partir de eventos e intenções registrados (sales.*). Não lê lançamentos
 * financeiros dos motoristas nem expõe nome ou e-mail de interessados.
 * Dados do provedor simulado ficam separados dos reais.
 */
final class SalesFunnelReport
{
    /** @return array<string, mixed> */
    public function build(CarbonImmutable $since, bool $simulated): array
    {
        return [
            'events' => $this->eventTotals($since, $simulated),
            'cohort' => $this->cohort($since, $simulated),
            'by_source' => $this->bySource($since, $simulated),
            'signups_by_source' => $this->signupsBySource($since),
            'recent_financial_events' => $this->recentFinancial($since, $simulated),
            'conversion_dispatches' => $this->dispatches($since),
        ];
    }

    /** Totais por evento no período (visitas medidas dependem de consentimento). */
    private function eventTotals(CarbonImmutable $since, bool $simulated): array
    {
        $rows = DB::select(
            "select event_name, count(*) as total, coalesce(sum(value), 0) as value_total
               from sales.funnel_events
              where occurred_at >= ? and (event_name in ('landing_view', 'sign_up') or is_simulated = ?)
              group by event_name",
            [$since, $simulated],
        );

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row->event_name] = ['count' => (int) $row->total, 'value' => $this->money($row->value_total)];
        }

        return $totals;
    }

    /**
     * Coorte de intenções criadas no período: quantas avançaram em cada etapa.
     * O abandono de cada etapa é a diferença para a etapa seguinte.
     */
    private function cohort(CarbonImmutable $since, bool $simulated): array
    {
        $row = DB::selectOne(
            "select count(*) as identified,
                    count(*) filter (where exists (select 1 from sales.checkout_sessions s where s.intent_id = i.id)) as checkout_started,
                    count(*) filter (where i.paid_at is not null and i.status <> 'requires_review') as paid,
                    count(*) filter (where i.status = 'activated') as activated,
                    count(*) filter (where i.status = 'payment_declined') as declined,
                    count(*) filter (where i.status = 'payment_pending') as pending,
                    count(*) filter (where i.status in ('abandoned', 'expired')) as abandoned_or_expired,
                    count(*) filter (where i.status = 'requires_review') as requires_review
               from sales.checkout_intents i
              where i.created_at >= ? and i.is_simulated = ?",
            [$since, $simulated],
        );

        return array_map('intval', (array) $row);
    }

    /** Conversão por origem/campanha (UTMs das intenções). */
    private function bySource(CarbonImmutable $since, bool $simulated): array
    {
        $rows = DB::select(
            "select coalesce(i.attribution->>'utm_source', '(direto)') as source,
                    coalesce(i.attribution->>'utm_campaign', '—') as campaign,
                    count(*) as identified,
                    count(*) filter (where exists (select 1 from sales.checkout_sessions s where s.intent_id = i.id)) as checkout_started,
                    count(p.id) as purchases,
                    coalesce(sum(p.value), 0) as revenue
               from sales.checkout_intents i
               left join sales.funnel_events p on p.intent_id = i.id and p.event_name = 'purchase'
              where i.created_at >= ? and i.is_simulated = ?
              group by 1, 2
              order by purchases desc, identified desc
              limit 50",
            [$since, $simulated],
        );

        return array_map(fn (object $row) => [
            'source' => $row->source,
            'campaign' => $row->campaign,
            'identified' => (int) $row->identified,
            'checkout_started' => (int) $row->checkout_started,
            'purchases' => (int) $row->purchases,
            'revenue' => $this->money($row->revenue),
        ], $rows);
    }

    /**
     * Cadastros gratuitos por origem/campanha (evento agregado "sign_up", sem
     * vínculo com contas). Sem UTM, o cadastro conta como "(direto)".
     */
    private function signupsBySource(CarbonImmutable $since): array
    {
        $rows = DB::select(
            "select coalesce(utm_source, '(direto)') as source,
                    coalesce(utm_medium, '—') as medium,
                    coalesce(utm_campaign, '—') as campaign,
                    count(*) as signups
               from sales.funnel_events
              where event_name = 'sign_up' and occurred_at >= ?
              group by 1, 2, 3
              order by signups desc, source
              limit 50",
            [$since],
        );

        return array_map(fn (object $row) => [
            'source' => $row->source,
            'medium' => $row->medium,
            'campaign' => $row->campaign,
            'signups' => (int) $row->signups,
        ], $rows);
    }

    private function recentFinancial(CarbonImmutable $since, bool $simulated): array
    {
        $rows = DB::select(
            "select event_name, value, currency, utm_source, utm_campaign, is_simulated, occurred_at
               from sales.funnel_events
              where occurred_at >= ? and is_simulated = ?
                and event_name in ('purchase', 'subscription_renewed', 'payment_pending', 'payment_declined', 'duplicate_payment', 'account_activated')
              order by occurred_at desc
              limit 30",
            [$since, $simulated],
        );

        return array_map(fn (object $row) => [
            'event' => $row->event_name,
            'value' => $row->value === null ? null : $this->money($row->value),
            'currency' => $row->currency,
            'utm_source' => $row->utm_source,
            'utm_campaign' => $row->utm_campaign,
            'is_simulated' => (bool) $row->is_simulated,
            'occurred_at' => CarbonImmutable::parse($row->occurred_at)->toIso8601String(),
        ], $rows);
    }

    private function dispatches(CarbonImmutable $since): array
    {
        $rows = DB::select(
            'select platform, status, count(*) as total from sales.conversion_dispatches where created_at >= ? group by platform, status order by platform, status',
            [$since],
        );

        return array_map(fn (object $row) => ['platform' => $row->platform, 'status' => $row->status, 'count' => (int) $row->total], $rows);
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
