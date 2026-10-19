<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Evaluation\Models\EvaluationFeedback;
use App\Domain\Evaluation\Models\EvaluationGrant;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Avaliar o N1Rota": situação do acesso de avaliação do tenant e envio de
 * avaliações pelo participante. Cada envio cria uma nova versão (histórico
 * preservado); após o fim do acesso há uma janela curta para a avaliação
 * final, sem reativar o acesso completo.
 */
final class EvaluationController extends Controller
{
    private const TEXT_MAX = 2000;

    public function show(Request $request): JsonResponse
    {
        $now = now()->toImmutable();
        $grant = EvaluationGrant::currentEvaluation();

        return response()->json(['data' => $this->payload($grant, $now, (string) $request->user()?->getAuthIdentifier())]);
    }

    public function storeFeedback(Request $request): JsonResponse
    {
        $now = now()->toImmutable();
        $userId = (string) $request->user()->getAuthIdentifier();
        $grant = EvaluationGrant::currentEvaluation();

        if ($grant === null || $grant->user_id !== $userId || ! $this->canSubmit($grant, $now)) {
            throw new ApiProblem(403, 'evaluation_closed', 'O envio de avaliações não está disponível para esta conta.');
        }

        $data = $request->validate([
            'overall' => ['required', 'integer', 'between:1,5'],
            'ease' => ['required', 'integer', 'between:1,5'],
            'features' => ['required', Rule::in(EvaluationFeedback::FEATURES)],
            'difficulties' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'suggestions' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
            'comment' => ['nullable', 'string', 'max:'.self::TEXT_MAX],
        ], [], [
            'overall' => 'avaliação geral',
            'ease' => 'facilidade de uso',
            'features' => 'funcionalidades',
            'difficulties' => 'dificuldades',
            'suggestions' => 'sugestões',
            'comment' => 'comentário final',
        ]);

        // Envios simultâneos do mesmo participante recebem versões distintas.
        DB::statement('select pg_advisory_xact_lock(hashtext(?))', ['evaluation.feedback:'.$grant->id]);
        $version = (int) EvaluationFeedback::query()->where('grant_id', $grant->id)->max('version') + 1;

        EvaluationFeedback::query()->create([
            'grant_id' => $grant->id,
            'user_id' => $userId,
            'version' => $version,
            'overall' => (int) $data['overall'],
            'ease' => (int) $data['ease'],
            'features' => $data['features'],
            'difficulties' => $this->clean($data['difficulties'] ?? null),
            'suggestions' => $this->clean($data['suggestions'] ?? null),
            'comment' => $this->clean($data['comment'] ?? null),
        ]);

        return response()->json(['data' => $this->payload($grant, $now, $userId)], 201);
    }

    /** @return array<string, mixed> */
    private function payload(?EvaluationGrant $grant, CarbonImmutable $now, string $userId): array
    {
        // Com a cobrança desligada, a avaliação não altera o acesso (todas as contas têm acesso completo).
        $enforced = (bool) config('n1rota.billing.enforce');

        if ($grant === null) {
            return ['grant' => null, 'feedback' => null, 'versions' => 0, 'can_submit' => false, 'feedback_until' => null, 'access_enforced' => $enforced];
        }

        $latest = EvaluationFeedback::query()->where('grant_id', $grant->id)->orderByDesc('version')->first();

        return [
            'grant' => [
                'status' => $grant->status($now),
                'days' => $grant->days,
                'starts_at' => $grant->starts_at->toIso8601String(),
                'ends_at' => $grant->ends_at?->toIso8601String(),
                'ended_at' => $grant->status($now) === EvaluationGrant::ACTIVE ? null : $grant->endedAt()?->toIso8601String(),
                'days_remaining' => $grant->daysRemaining($now),
            ],
            'feedback' => $latest === null ? null : [
                'version' => $latest->version,
                'overall' => $latest->overall,
                'ease' => $latest->ease,
                'features' => $latest->features,
                'difficulties' => $latest->difficulties,
                'suggestions' => $latest->suggestions,
                'comment' => $latest->comment,
                'created_at' => $latest->created_at?->toIso8601String(),
            ],
            'versions' => (int) EvaluationFeedback::query()->where('grant_id', $grant->id)->count(),
            'can_submit' => $grant->user_id === $userId && $this->canSubmit($grant, $now),
            'feedback_until' => $grant->feedbackUntil()->toIso8601String(),
            'access_enforced' => $enforced,
        ];
    }

    private function canSubmit(EvaluationGrant $grant, CarbonImmutable $now): bool
    {
        return $grant->status($now) !== EvaluationGrant::PENDING && $now->lessThanOrEqualTo($grant->feedbackUntil());
    }

    /** Texto puro: sem caracteres de controle (mantém quebras de linha); exibido sempre escapado. */
    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value));

        return $value === '' ? null : $value;
    }
}
