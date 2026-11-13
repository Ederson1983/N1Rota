<?php

namespace App\Domain\Central;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Outbox transacional para a Nissitech Central. record() deve ser chamado dentro da transação do
 * fato de negócio (assinatura, cobrança, pagamento, suporte): o evento e o fato nascem ou somem
 * juntos. A versão do agregado é atribuída aqui, sob trava da linha do contador, e o event_id é
 * fixo: reenvios mantêm id e corpo (a Central deduplica).
 */
final class CentralOutbox
{
    public const SCHEMA_VERSION = '2026-11-v1';

    /** @param array<string, mixed> $payload */
    public function record(string $eventType, string $aggregateType, string $aggregateId, array $payload, ?CarbonImmutable $occurredAt = null, bool $backfill = false): string
    {
        $version = (int) DB::scalar(<<<'SQL'
            insert into integration.central_aggregates (aggregate_type, aggregate_id, version) values (?, ?, 1)
            on conflict (aggregate_type, aggregate_id) do update set version = integration.central_aggregates.version + 1
            returning version
            SQL, [$aggregateType, $aggregateId]);
        $eventId = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        DB::table('integration.central_outbox')->insert([
            'id' => (string) Str::uuid7(), 'event_id' => $eventId, 'event_type' => $eventType, 'aggregate_type' => $aggregateType,
            'aggregate_id' => $aggregateId, 'aggregate_version' => $version, 'occurred_at' => ($occurredAt ?? $now)->utc(),
            'correlation_id' => (string) Str::uuid(), 'backfill' => $backfill,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => 'pending', 'next_attempt_at' => $now, 'created_at' => $now,
        ]);

        return $eventId;
    }

    /** Corpo exato enviado (estável entre tentativas: só timestamp e assinatura mudam). */
    public static function body(object $row): string
    {
        return json_encode([
            'event_id' => $row->event_id, 'schema_version' => self::SCHEMA_VERSION, 'event_type' => $row->event_type,
            'product_id' => (string) config('n1rota.central.product_id'), 'environment' => (string) config('n1rota.central.environment'),
            'aggregate_type' => $row->aggregate_type, 'aggregate_id' => $row->aggregate_id, 'aggregate_version' => (int) $row->aggregate_version,
            'occurred_at' => CarbonImmutable::parse($row->occurred_at)->utc()->format('Y-m-d\TH:i:s\Z'), 'correlation_id' => $row->correlation_id,
            'backfill' => (bool) $row->backfill, 'payload' => json_decode((string) $row->payload, true),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
