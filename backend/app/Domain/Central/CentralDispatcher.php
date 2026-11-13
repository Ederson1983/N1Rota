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

    /** @return array{claimed: int, delivered: int, retry: int, failed: int, skipped: string|null} */
    public function dispatch(?int $limit = null): array
    {
        $stats = ['claimed' => 0, 'delivered' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => null];
        if (! $this->configured()) {
            $stats['skipped'] = 'Central não configurada: eventos mantidos na outbox.';

            return $stats;
        }
        $this->recoverExpired();
        $limit ??= (int) config('n1rota.central.batch', 20);
        $claimed = DB::transaction(function () use ($limit) {
            $now = CarbonImmutable::now('UTC');
            $rows = DB::table('integration.central_outbox')->where('status', 'pending')->where('next_attempt_at', '<=', $now)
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

    /** @return array{pending: int, failed: int, delivered: int, oldest_pending_at: string|null} */
    public function health(): array
    {
        $q = DB::table('integration.central_outbox');

        return ['pending' => (clone $q)->whereIn('status', ['pending', 'sending'])->count(), 'failed' => (clone $q)->where('status', 'failed')->count(),
            'delivered' => (clone $q)->where('status', 'delivered')->count(), 'oldest_pending_at' => (clone $q)->whereIn('status', ['pending', 'sending'])->min('created_at')];
    }
}
