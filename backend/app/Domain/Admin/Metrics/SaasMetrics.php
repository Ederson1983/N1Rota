<?php

namespace App\Domain\Admin\Metrics;

use Carbon\CarbonImmutable;

/**
 * Indicadores de receita recorrente (MRR) e churn a partir do histórico
 * imutável das assinaturas. Classe pura: recebe os eventos e calcula.
 *
 * Definições (documentadas também no painel):
 *
 * - MRR em T: soma, por assinatura, do valor mensal normalizado gravado no
 *   último evento até T (plano anual ÷ 12). Só "ativa" e "pagamento
 *   pendente" geram receita recorrente; aguardando 1º pagamento, suspensa,
 *   cancelada e encerrada valem 0. Valores avulsos e estornos não entram.
 * - Movimentação entre S e E, por cliente (tenant), comparando o MRR do
 *   cliente em S (a) e em E (b):
 *     novo          a = 0, b > 0 e o cliente nunca teve MRR antes de S
 *     reativação    a = 0, b > 0 e o cliente já teve MRR antes de S
 *     expansão      a > 0, b > a   (b − a)
 *     contração     a > 0, 0 < b < a (a − b)
 *     perdido       a > 0, b = 0   (a)
 *   MRR(E) = MRR(S) + novo + reativação + expansão − contração − perdido.
 *   (Quem entra e sai dentro do mesmo período não aparece: é uma foto
 *   entre as duas datas.)
 * - Churn de clientes: clientes pagantes em S que não são pagantes em E ÷
 *   clientes pagantes em S (coorte de S; novos do período não entram).
 * - Churn bruto de receita: (perdido + contração) ÷ MRR(S).
 * - Churn líquido de receita: (perdido + contração − expansão) ÷ MRR(S);
 *   negativo quando a expansão supera as perdas.
 * - Sem base (denominador 0), a taxa é nula — nunca 0% nem divisão por zero.
 *
 * Os eventos devem chegar na ordem em que foram gravados (data e id
 * UUIDv7): eventos no mesmo instante mantêm essa ordem (ordenação estável).
 */
final class SaasMetrics
{
    /** @var array<string, list<array{at: CarbonImmutable, amount: string}>> eventos por assinatura, em ordem */
    private array $timeline = [];

    /** @var array<string, string> assinatura → cliente */
    private array $customerOf = [];

    /**
     * @param  iterable<array{subscription_id: string, tenant_id: string, monthly_amount: string|float|int|null, occurred_at: CarbonImmutable|string}>  $events
     */
    public function __construct(iterable $events)
    {
        foreach ($events as $event) {
            $id = (string) $event['subscription_id'];
            $this->customerOf[$id] = (string) $event['tenant_id'];
            $this->timeline[$id][] = [
                'at' => $event['occurred_at'] instanceof CarbonImmutable ? $event['occurred_at'] : CarbonImmutable::parse($event['occurred_at']),
                'amount' => self::money($event['monthly_amount'] ?? 0),
            ];
        }

        foreach ($this->timeline as &$events) {
            usort($events, fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        }
    }

    public function mrrAt(CarbonImmutable $at): string
    {
        return array_reduce($this->byCustomer($at), fn (string $sum, string $amount): string => bcadd($sum, $amount, 2), '0.00');
    }

    /** @return array<string, mixed> */
    public function period(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $before = $this->byCustomer($start);
        $after = $this->byCustomer($end);
        $movement = ['new' => '0.00', 'reactivation' => '0.00', 'expansion' => '0.00', 'contraction' => '0.00', 'churned' => '0.00'];
        $counts = ['new' => 0, 'reactivation' => 0, 'churned' => 0, 'paying_at_start' => 0, 'paying_at_end' => 0];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $customer) {
            $a = $before[$customer] ?? '0.00';
            $b = $after[$customer] ?? '0.00';
            $paidBefore = bccomp($a, '0', 2) > 0;
            $paidAfter = bccomp($b, '0', 2) > 0;
            $counts['paying_at_start'] += $paidBefore ? 1 : 0;
            $counts['paying_at_end'] += $paidAfter ? 1 : 0;

            if (! $paidBefore && $paidAfter) {
                $kind = $this->everPaidBefore($customer, $start) ? 'reactivation' : 'new';
                $movement[$kind] = bcadd($movement[$kind], $b, 2);
                $counts[$kind]++;
            } elseif ($paidBefore && ! $paidAfter) {
                $movement['churned'] = bcadd($movement['churned'], $a, 2);
                $counts['churned']++;
            } elseif ($paidBefore && bccomp($b, $a, 2) > 0) {
                $movement['expansion'] = bcadd($movement['expansion'], bcsub($b, $a, 2), 2);
            } elseif ($paidBefore && bccomp($b, $a, 2) < 0) {
                $movement['contraction'] = bcadd($movement['contraction'], bcsub($a, $b, 2), 2);
            }
        }

        $mrrStart = $this->sum($before);
        $losses = bcadd($movement['churned'], $movement['contraction'], 2);

        return [
            'mrr_start' => $mrrStart,
            'mrr_end' => $this->sum($after),
            'movement' => $movement,
            'customers' => $counts,
            'customer_churn_rate' => self::rate((string) $counts['churned'], (string) $counts['paying_at_start']),
            'gross_revenue_churn_rate' => self::rate($losses, $mrrStart),
            'net_revenue_churn_rate' => self::rate(bcsub($losses, $movement['expansion'], 2), $mrrStart),
        ];
    }

    /**
     * MRR no fim de cada mês (o mês corrente é medido em $now).
     *
     * @return list<array{month: string, mrr: string}>
     */
    public function monthlyEvolution(CarbonImmutable $now, int $months = 12): array
    {
        $series = [];
        for ($offset = $months - 1; $offset >= 0; $offset--) {
            $month = $now->startOfMonth()->subMonthsNoOverflow($offset);
            $at = $offset === 0 ? $now : $month->endOfMonth();
            $series[] = ['month' => $month->format('Y-m'), 'mrr' => $this->mrrAt($at)];
        }

        return $series;
    }

    /** @return array<string, string> MRR por cliente em T (somente clientes com assinatura conhecida até T) */
    private function byCustomer(CarbonImmutable $at): array
    {
        $totals = [];
        foreach ($this->timeline as $subscription => $events) {
            $amount = null;
            foreach ($events as $event) {
                if ($event['at']->greaterThan($at)) {
                    break;
                }
                $amount = $event['amount'];
            }
            if ($amount !== null) {
                $customer = $this->customerOf[$subscription];
                $totals[$customer] = bcadd($totals[$customer] ?? '0.00', $amount, 2);
            }
        }

        return $totals;
    }

    private function everPaidBefore(string $customer, CarbonImmutable $start): bool
    {
        foreach ($this->timeline as $subscription => $events) {
            if ($this->customerOf[$subscription] !== $customer) {
                continue;
            }
            foreach ($events as $event) {
                if ($event['at']->greaterThanOrEqualTo($start)) {
                    break;
                }
                if (bccomp($event['amount'], '0', 2) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param  array<string, string>  $amounts */
    private function sum(array $amounts): string
    {
        return array_reduce($amounts, fn (string $sum, string $amount): string => bcadd($sum, $amount, 2), '0.00');
    }

    /** Percentual com 2 casas; nulo sem base. */
    private static function rate(string $part, string $base): ?string
    {
        return bccomp($base, '0', 2) === 0 ? null : bcdiv(bcmul($part, '100', 6), $base, 2);
    }

    private static function money(string|float|int $value): string
    {
        return bcadd((string) $value, '0', 2);
    }
}
