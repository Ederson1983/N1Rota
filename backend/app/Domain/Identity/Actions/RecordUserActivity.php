<?php

namespace App\Domain\Identity\Actions;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Última atividade do motorista: um único horário por usuário (sem histórico),
 * gravado no máximo uma vez por minuto.
 *
 * A gravação fica para o encerramento da requisição (depois da resposta), fora
 * da transação do tenant: essa transação é desfeita quando a resposta é um
 * erro (ex.: 403 de e-mail não confirmado), e a atividade se perderia junto.
 *
 * A condição fica no próprio UPDATE: requisições simultâneas (várias abas)
 * disputam a mesma linha e só a primeira do minuto grava. A sessão guarda a
 * última gravação para evitar idas ao banco a cada requisição.
 */
final class RecordUserActivity
{
    public const INTERVAL_SECONDS = 60;

    private const SESSION_KEY = 'n1rota.last_seen_written';

    public function handle(Request $request, string $userId): void
    {
        $session = $request->session();
        $now = now();
        $written = $session->get(self::SESSION_KEY);

        if (is_int($written) && $now->getTimestamp() - $written < self::INTERVAL_SECONDS) {
            return;
        }

        $session->put(self::SESSION_KEY, $now->getTimestamp());

        $at = $now->format('Y-m-d H:i:s.uP');
        app()->terminating(fn () => rescue(fn () => $this->write($userId, $at)));
    }

    public function write(string $userId, string $at): void
    {
        DB::update(
            'update core.users set last_seen_at = ?::timestamptz
             where id = ? and (last_seen_at is null or last_seen_at <= ?::timestamptz - make_interval(secs => ?))',
            [$at, $userId, $at, self::INTERVAL_SECONDS],
        );
    }
}
