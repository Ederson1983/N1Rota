<?php

namespace App\Domain\Sales;

use App\Domain\Identity\Models\User;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Notifications\ActivateAccountNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Links de ativação de contas criadas após o pagamento. Só o hash SHA-256
 * do token é gravado; emitir um novo link invalida os anteriores; o uso é
 * único e com prazo.
 */
final class ActivationTokens
{
    public const TOKEN_LENGTH = 64;

    /** Emite um novo link e envia o e-mail depois do commit da transação corrente. */
    public function issueAndSend(User $user, CheckoutIntent $intent): void
    {
        $token = Str::random(self::TOKEN_LENGTH);

        DB::update('update sales.activation_tokens set used_at = now() where user_id = ? and used_at is null', [$user->getKey()]);
        DB::insert(
            'insert into sales.activation_tokens (id, user_id, intent_id, token_hash, expires_at, created_at) values (?, ?, ?, ?, ?, now())',
            [(string) Str::uuid7(), $user->getKey(), $intent->getKey(), self::hash($token), now()->addHours((int) config('n1rota.sales.activation_link_hours'))],
        );

        $notification = new ActivateAccountNotification($token, $intent->public_id, $intent->plan->name, $intent->is_simulated);
        DB::afterCommit(fn () => rescue(fn () => $user->notify($notification)));
    }

    /**
     * Situação do token sem consumi-lo.
     *
     * @return array{status: 'valid'|'expired'|'invalid', user_id?: string, intent_id?: string, id?: string}
     */
    public function inspect(string $token, bool $lock = false): array
    {
        if (strlen($token) !== self::TOKEN_LENGTH) {
            return ['status' => 'invalid'];
        }

        $row = DB::selectOne(
            'select id, user_id, intent_id, expires_at, used_at from sales.activation_tokens where token_hash = ?'.($lock ? ' for update' : ''),
            [self::hash($token)],
        );

        if ($row === null || $row->used_at !== null) {
            return ['status' => 'invalid'];
        }

        if (now()->greaterThanOrEqualTo($row->expires_at)) {
            return ['status' => 'expired', 'intent_id' => $row->intent_id];
        }

        return ['status' => 'valid', 'id' => $row->id, 'user_id' => $row->user_id, 'intent_id' => $row->intent_id];
    }

    public function consume(string $id): void
    {
        DB::update('update sales.activation_tokens set used_at = now() where id = ?', [$id]);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
