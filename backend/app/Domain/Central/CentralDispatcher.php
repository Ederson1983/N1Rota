<?php

namespace App\Domain\Central;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Despacho da outbox para a Central (n1rota:central:dispatch, agendado a cada minuto). Reivindica
 * com posse (SKIP LOCKED + lease), chama a Central fora de transação e assina cada tentativa com
 * timestamp novo sobre o MESMO corpo. 202 confirma; 409 (mesmo id, outro corpo) e 422 ficam como
 * falha visível; 401/429/5xx/sem resposta voltam à fila com backoff. Sem configuração, os eventos
 * permanecem pendentes (a operação do produto nunca depende da Central).
 */
final class CentralDispatcher
{
    public const LEASE_SECONDS = 60;

    public function configured(): bool
    {
        return config('n1rota.central.url') !== '' && config('n1rota.central.key_id') !== '' && config('n1rota.central.secret') !== '';
    }

    /**
     * @param  list<string>  $eventIds  recorte do piloto: só estes eventos
     * @param  list<string>  $aggregateIds  recorte do piloto: só estes agregados
     * @return array{claimed: int, delivered: int, retry: int, failed: int, skipped: string|null}
     */
    public function dispatch(?int $limit = null, array $eventIds = [], array $aggregateIds = []): array
    {
        $stats = ['claimed' => 0, 'delivered' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => null];
        if (! $this->configured()) {
            $stats['skipped'] = 'Central não configurada: eventos mantidos na outbox.';

            return $stats;
        }
        $this->recoverExpired();
        $limit ??= (int) config('n1rota.central.batch', 20);
        $claimed = DB::transaction(function () use ($limit, $eventIds, $aggregateIds) {
            $now = CarbonImmutable::now('UTC');
            $rows = DB::table('integration.central_outbox')->where('status', 'pending')->where('next_attempt_at', '<=', $now)
                ->when($eventIds !== [], fn ($q) => $q->whereIn('event_id', $eventIds))
                ->when($aggregateIds !== [], fn ($q) => $q->whereIn('aggregate_id', $aggregateIds))
                ->orderBy('created_at')->orderBy('id')->limit($limit)->lock('for update skip locked')->get();
            foreach ($rows as $row) {
                $row->claim_token = (string) Str::uuid();
                DB::table('integration.central_outbox')->where('id', $row->id)->update([
                    'status' => 'sending', 'claim_token' => $row->claim_token, 'lease_until' => $now->addSeconds(self::LEASE_SECONDS), 'attempts' => DB::raw('attempts + 1'),
                ]);
            }

            return $rows;
        });
        foreach ($claimed as $row) {
            $stats['claimed']++;
            [$outcome, $status, $reason] = $this->send($row);
            $this->settle($row, $outcome, $status, $reason);
            $stats[$outcome]++;
        }

        return $stats;
    }

    /** @return array{0: 'delivered'|'retry'|'failed', 1: int|null, 2: string|null} */
    private function send(object $row): array
    {
        $body = CentralOutbox::body($row);
        $ts = (string) CarbonImmutable::now('UTC')->getTimestamp();
        $url = config('n1rota.central.url').'/api/v1/integrations/products/'.config('n1rota.central.product_id').'/events';
        try {
            $response = Http::timeout((int) config('n1rota.central.timeout_seconds', 10))->withHeaders([
                'X-Nissitech-Key-Id' => (string) config('n1rota.central.key_id'),
                'X-Nissitech-Timestamp' => $ts,
                'X-Nissitech-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, (string) config('n1rota.central.secret')),
            ])->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException) {
            return ['retry', null, 'Central indisponível ou sem resposta; nova tentativa programada.'];
        } catch (Throwable $e) {
            Log::warning('central_outbox_transport_error', ['outbox_id' => $row->id, 'exception' => $e::class]);

            return ['retry', null, 'Falha de transporte; nova tentativa programada.'];
        }
        $status = $response->status();

        return match (true) {
            $status === 202 || $status === 200 => ['delivered', $status, null],
            $status === 409 => ['failed', $status, 'A Central recebeu este event_id com outro conteúdo (409).'],
            $status === 422 => ['failed', $status, 'Evento recusado pelo contrato da Central (422): '.mb_substr((string) $response->json('error.code'), 0, 60)],
            // 401: credencial ou relógio; corrigido o ambiente, a mesma tentativa passa.
            default => ['retry', $status, "Central respondeu {$status}; nova tentativa programada."],
        };
    }

    private function settle(object $row, string $outcome, ?int $status, ?string $reason): void
    {
        DB::transaction(function () use ($row, $outcome, $status, $reason) {
            $current = DB::table('integration.central_outbox')->where('id', $row->id)->lockForUpdate()->first();
            if ($current->status !== 'sending' || $current->claim_token !== $row->claim_token) {
                return;
            }
            $now = CarbonImmutable::now('UTC');
            $attempts = (int) $current->attempts;
            DB::table('integration.central_outbox')->where('id', $row->id)->update(match ($outcome) {
                'delivered' => ['status' => 'delivered', 'delivered_at' => $now, 'claim_token' => null, 'lease_until' => null, 'last_http_status' => $status, 'last_error' => null],
                'failed' => ['status' => 'failed', 'claim_token' => null, 'lease_until' => null, 'last_http_status' => $status, 'last_error' => $reason],
                default => ['status' => 'pending', 'claim_token' => null, 'lease_until' => null, 'last_http_status' => $status, 'last_error' => $reason,
                    'next_attempt_at' => $now->addSeconds(min(3600, 30 * (2 ** min(7, $attempts - 1))))],
            });
        });
    }

    /** Posse vencida volta à fila: o mesmo event_id é reenviado e a Central deduplica. */
    public function recoverExpired(): int
    {
        return DB::table('integration.central_outbox')->where('status', 'sending')->where('lease_until', '<', CarbonImmutable::now('UTC'))
            ->update(['status' => 'pending', 'claim_token' => null, 'lease_until' => null, 'last_error' => 'Envio interrompido; será repetido com o mesmo event_id.']);
    }

    /**
     * Reenvio AUTORIZADO de eventos já entregues (ou com falha): voltam à fila com o MESMO event_id e o
     * MESMO corpo; o transporte renova timestamp e assinatura. A Central responde "duplicate" e mantém
     * um único registro. Devolve quantos voltaram à fila.
     *
     * @param  list<string>  $eventIds
     */
    public function redeliver(array $eventIds): int
    {
        return DB::table('integration.central_outbox')->whereIn('event_id', $eventIds)->whereIn('status', ['delivered', 'failed'])
            ->update(['status' => 'pending', 'delivered_at' => null, 'next_attempt_at' => CarbonImmutable::now('UTC'), 'last_error' => 'Reenvio autorizado: mesmo event_id e corpo.']);
    }

    /**
     * Estado operacional (sem segredos): configuração, pendentes, idade do mais antigo, em envio,
     * retentativas, falhas, último envio entregue e último status HTTP, e pendentes por tipo.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $q = DB::table('integration.central_outbox');
        $now = CarbonImmutable::now('UTC');
        $oldest = (clone $q)->whereIn('status', ['pending', 'sending'])->min('created_at');
        $last = (clone $q)->whereNotNull('delivered_at')->orderByDesc('delivered_at')->first(['event_type', 'delivered_at', 'last_http_status']);
        $lastAttempt = (clone $q)->whereNotNull('last_http_status')->orderByDesc('created_at')->value('last_http_status');

        return [
            'configured' => $this->configured(), 'environment' => (string) config('n1rota.central.environment'),
            'pending' => (clone $q)->where('status', 'pending')->count(), 'sending' => (clone $q)->where('status', 'sending')->count(),
            'retrying' => (clone $q)->where('status', 'pending')->where('attempts', '>', 0)->count(), 'failed' => (clone $q)->where('status', 'failed')->count(),
            'delivered' => (clone $q)->where('status', 'delivered')->count(),
            'oldest_pending_at' => $oldest === null ? null : CarbonImmutable::parse($oldest)->utc()->toIso8601ZuluString(),
            'oldest_pending_age_seconds' => $oldest === null ? null : (int) CarbonImmutable::parse($oldest)->diffInSeconds($now, true),
            'last_delivered' => $last === null ? null : ['event_type' => $last->event_type, 'at' => CarbonImmutable::parse($last->delivered_at)->utc()->toIso8601ZuluString(), 'http_status' => $last->last_http_status],
            'last_http_status' => $lastAttempt,
            'pending_by_type' => (clone $q)->whereIn('status', ['pending', 'sending'])->groupBy('event_type')->orderBy('event_type')->selectRaw('event_type, count(*) as n')->pluck('n', 'event_type')->all(),
            'failures' => (clone $q)->where('status', 'failed')->orderByDesc('created_at')->limit(10)->get(['event_id', 'event_type', 'last_http_status', 'last_error'])
                ->map(fn ($f) => (array) $f)->all(),
        ];
    }

    /** @return array{pending: int, failed: int, delivered: int, oldest_pending_at: string|null} */
    public function health(): array
    {
        $q = DB::table('integration.central_outbox');

        return ['pending' => (clone $q)->whereIn('status', ['pending', 'sending'])->count(), 'failed' => (clone $q)->where('status', 'failed')->count(),
            'delivered' => (clone $q)->where('status', 'delivered')->count(), 'oldest_pending_at' => (clone $q)->whereIn('status', ['pending', 'sending'])->min('created_at')];
    }
}
