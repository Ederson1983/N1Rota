<?php

namespace App\Domain\Support;

use App\Domain\Tenancy\Database\TenantTransaction;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Anexos das respostas da equipe (message.attachments do retorno da Nissitech Central).
 *
 * - record(): na transação do retorno (RLS do titular), registra cada referência como pendente,
 *   ligada ao protocolo e à mensagem; reentrega não duplica (mensagem + id do anexo na Central).
 *   Referência fora do contrato fica registrada como "rejected" — a mensagem nunca é perdida.
 * - fetchDue(): busca servidor a servidor no endereço CONFIGURADO da Central (o fetch_path do
 *   payload só é conferido, nunca usado como destino), com a credencial da integração (HMAC),
 *   valida tamanho, sha256, tipo real do conteúdo e extensão, e guarda em disco privado por titular.
 *   Indisponibilidade da Central volta com espera crescente; recusa definitiva ou conteúdo
 *   divergente fica "failed", visível, e pode ser repetido (--retry-failed).
 * - O titular baixa pelo N1Rota (SupportController::attachment), nunca é levado à Central.
 */
final class CentralAttachments
{
    public const FETCH_PATH = '/api/v1/integrations/products/n1rota/support/attachments';

    public const MAX_BYTES = 15 * 1024 * 1024;

    public const MAX_ATTEMPTS = 8;

    /** Tipo declarado → extensões aceitas (mesma lista da Central). */
    public const TYPES = [
        'application/pdf' => ['pdf'], 'image/png' => ['png'], 'image/jpeg' => ['jpg', 'jpeg'], 'text/plain' => ['txt', 'log'],
        'text/csv' => ['csv'], 'application/zip' => ['zip'],
    ];

    public function __construct(private readonly TenantTransaction $tenantTransaction) {}

    /**
     * @param  array<mixed>  $refs  message.attachments recebido da Central
     */
    public function record(string $tenantId, string $ticketId, string $messageId, array $refs): void
    {
        $now = CarbonImmutable::now('UTC');
        foreach (array_slice($refs, 0, 10) as $ref) {
            $problem = self::invalid($ref);
            $id = is_array($ref) && is_string($ref['id'] ?? null) && Str::isUuid($ref['id']) ? $ref['id'] : null;
            if ($id === null) {
                Log::warning('central_attachment_ref_unusable', ['message_id' => $messageId]);

                continue; // sem identidade não há o que deduplicar nem buscar
            }
            DB::table('support.attachments')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'ticket_id' => $ticketId, 'message_id' => $messageId, 'central_attachment_id' => $id,
                'name' => mb_substr(self::safeName((string) ($ref['name'] ?? 'anexo')), 0, 255), 'content_type' => mb_substr((string) ($ref['content_type'] ?? ''), 0, 120),
                'size_bytes' => max(0, min(self::MAX_BYTES + 1, (int) ($ref['size'] ?? 0))), 'sha256' => preg_match('/^[a-f0-9]{64}$/', (string) ($ref['sha256'] ?? '')) === 1 ? $ref['sha256'] : str_repeat('0', 64),
                'status' => $problem === null ? 'pending' : 'rejected', 'last_error' => $problem, 'next_attempt_at' => null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** @return array{claimed: int, available: int, retry: int, failed: int} */
    public function fetchDue(int $limit = 20): array
    {
        $stats = ['claimed' => 0, 'available' => 0, 'retry' => 0, 'failed' => 0];
        if ((string) config('n1rota.central.url') === '' || (string) config('n1rota.central.secret') === '') {
            return $stats;
        }
        foreach (DB::select('select id, tenant_id from support.attachments_due(?)', [$limit]) as $due) {
            $stats['claimed']++;
            $row = $this->tenantTransaction->run((string) $due->tenant_id, fn () => DB::table('support.attachments')->where('id', $due->id)->where('status', 'pending')->first());
            if ($row === null) {
                continue;
            }
            [$outcome, $content, $reason] = $this->download($row);
            $stats[$this->settle($row, $outcome, $content, $reason)]++;
        }

        return $stats;
    }

    /** Devolve à fila os anexos que falharam (depois de corrigida a causa), cada um sob o RLS do titular. */
    public function retryFailed(int $limit = 100): int
    {
        $count = 0;
        foreach (DB::select('select id, tenant_id from support.attachments_failed(?)', [$limit]) as $failed) {
            $count += (int) $this->tenantTransaction->run((string) $failed->tenant_id, fn () => DB::table('support.attachments')->where('id', $failed->id)->where('status', 'failed')
                ->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'updated_at' => CarbonImmutable::now('UTC')]));
        }

        return $count;
    }

    /** @return array{0: 'available'|'retry'|'failed', 1: ?string, 2: ?string} */
    private function download(object $row): array
    {
        $body = json_encode(['attachment_id' => $row->central_attachment_id], JSON_THROW_ON_ERROR);
        $ts = (string) CarbonImmutable::now('UTC')->getTimestamp();
        try {
            $response = Http::timeout((int) config('n1rota.central.timeout_seconds', 10))->withHeaders([
                'X-Nissitech-Key-Id' => (string) config('n1rota.central.key_id'),
                'X-Nissitech-Timestamp' => $ts,
                'X-Nissitech-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, (string) config('n1rota.central.secret')),
            ])->withBody($body, 'application/json')->post(config('n1rota.central.url').self::FETCH_PATH);
        } catch (ConnectionException) {
            return ['retry', null, 'Central indisponível ou sem resposta; nova tentativa programada.'];
        } catch (Throwable $e) {
            Log::warning('central_attachment_transport_error', ['attachment_id' => $row->id, 'exception' => $e::class]);

            return ['retry', null, 'Falha de transporte; nova tentativa programada.'];
        }
        $status = $response->status();
        if ($status === 429 || $status >= 500 || $status === 401) {
            return ['retry', null, "Central respondeu {$status}; nova tentativa programada."];
        }
        if ($status !== 200) {
            return ['failed', null, "A Central recusou o anexo ({$status})."];
        }
        $content = $response->body();
        $problem = match (true) {
            strlen($content) > self::MAX_BYTES => 'Arquivo acima do limite.',
            strlen($content) !== (int) $row->size_bytes => 'Tamanho diferente do informado pela Central.',
            ! hash_equals((string) $row->sha256, hash('sha256', $content)) => 'Conteúdo diferente do informado (sha256).',
            ! self::typeMatches((string) $row->content_type, (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: '') => 'Tipo real do arquivo diferente do informado.',
            default => null,
        };

        return $problem === null ? ['available', $content, null] : ['failed', null, $problem];
    }

    /** @return 'available'|'retry'|'failed' */
    private function settle(object $row, string $outcome, ?string $content, ?string $reason): string
    {
        $path = 'support-attachments/'.$row->tenant_id.'/'.$row->ticket_id.'/'.$row->id;
        if ($outcome === 'available' && ! Storage::disk('local')->put($path, (string) $content)) {
            [$outcome, $reason] = ['retry', 'Falha ao gravar o arquivo; nova tentativa programada.'];
        }

        return $this->tenantTransaction->run((string) $row->tenant_id, function () use ($row, $outcome, $reason, $path) {
            $current = DB::table('support.attachments')->where('id', $row->id)->lockForUpdate()->first();
            if ($current === null || $current->status !== 'pending') {
                return 'available'; // outro worker concluiu antes
            }
            $now = CarbonImmutable::now('UTC');
            $attempts = (int) $current->attempts + 1;
            if ($outcome === 'retry' && $attempts >= self::MAX_ATTEMPTS) {
                [$outcome, $reason] = ['failed', "Tentativas esgotadas ({$attempts}). Última falha: {$reason}"];
            }
            DB::table('support.attachments')->where('id', $row->id)->update(match ($outcome) {
                'available' => ['status' => 'available', 'storage_path' => $path, 'available_at' => $now, 'attempts' => $attempts, 'last_error' => null, 'next_attempt_at' => null, 'updated_at' => $now],
                'failed' => ['status' => 'failed', 'attempts' => $attempts, 'last_error' => mb_substr((string) $reason, 0, 300), 'next_attempt_at' => null, 'updated_at' => $now],
                default => ['attempts' => $attempts, 'last_error' => mb_substr((string) $reason, 0, 300), 'next_attempt_at' => $now->addSeconds(min(3600, 60 * (2 ** min(6, $attempts - 1)))), 'updated_at' => $now],
            });

            return $outcome;
        });
    }

    private static function invalid(mixed $ref): ?string
    {
        if (! is_array($ref)) {
            return 'Referência de anexo fora do contrato.';
        }
        $name = (string) ($ref['name'] ?? '');
        $type = (string) ($ref['content_type'] ?? '');
        $ext = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            ($ref['fetch_path'] ?? null) !== self::FETCH_PATH => 'Endereço de busca fora do contrato.',
            ! isset(self::TYPES[$type]) => 'Tipo de arquivo não aceito.',
            ! in_array($ext, self::TYPES[$type], true) => 'Extensão incompatível com o tipo informado.',
            ! is_int($ref['size'] ?? null) || $ref['size'] < 1 || $ref['size'] > self::MAX_BYTES => 'Tamanho fora do limite.',
            preg_match('/^[a-f0-9]{64}$/', (string) ($ref['sha256'] ?? '')) !== 1 => 'Resumo (sha256) ausente ou inválido.',
            default => null,
        };
    }

    /** CSV é detectado como texto puro; o resto precisa bater com o declarado. */
    private static function typeMatches(string $declared, string $detected): bool
    {
        return $declared === $detected || ($declared === 'text/csv' && in_array($detected, ['text/plain', 'text/csv'], true))
            || ($declared === 'text/plain' && $detected === 'text/x-log');
    }

    private static function safeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $clean = preg_replace('/[\x00-\x1F\x7F"]+/u', '', $base) ?? '';

        return $clean === '' ? 'anexo' : $clean;
    }
}
