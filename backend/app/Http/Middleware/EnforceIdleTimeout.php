<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Actions\RecordUserActivity;
use App\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Inatividade (decisão do proprietário): 30 minutos sem atividade real
 * encerram a autenticação, sem exceção e sem reautenticação automática.
 *
 * A hora da última atividade fica na sessão (servidor). Requisições
 * automáticas do SPA enviam o cabeçalho X-N1Rota-Passive e não renovam o
 * prazo. Vencido o prazo, a sessão é invalidada e a resposta é 401
 * "session_expired" (o SPA volta ao login com o aviso).
 */
final class EnforceIdleTimeout
{
    public const PASSIVE_HEADER = 'X-N1Rota-Passive';

    public function handle(Request $request, Closure $next, string $guard = 'web'): Response
    {
        if (! $request->hasSession() || ! Auth::guard($guard)->check()) {
            return $next($request);
        }

        $session = $request->session();
        $key = self::key($guard);
        $last = $session->get($key);
        $now = now()->getTimestamp();

        if (is_int($last) && $now - $last >= self::limitSeconds()) {
            Auth::guard($guard)->logout();
            $session->invalidate();
            $session->regenerateToken();

            throw new ApiProblem(401, 'session_expired', 'Sua sessão terminou após 30 minutos sem uso. Entre novamente.');
        }

        $passive = $request->headers->has(self::PASSIVE_HEADER);
        if (! is_int($last) || ! $passive) {
            $session->put($key, $now);
        }

        // Última atividade só de motoristas e só em uso real (requisições automáticas não contam).
        if ($guard === 'web' && ! $passive) {
            app(RecordUserActivity::class)->handle($request, (string) Auth::guard($guard)->id());
        }

        return $next($request);
    }

    /** Marca o início da atividade (login e cadastro). */
    public static function touch(Request $request, string $guard = 'web'): void
    {
        $request->session()->put(self::key($guard), now()->getTimestamp());
    }

    public static function limitSeconds(): int
    {
        return max(1, (int) config('n1rota.auth.idle_minutes')) * 60;
    }

    private static function key(string $guard): string
    {
        return "n1rota.last_activity.{$guard}";
    }
}
