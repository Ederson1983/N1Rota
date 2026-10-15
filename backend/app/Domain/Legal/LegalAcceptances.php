<?php

namespace App\Domain\Legal;

use App\Domain\Legal\Models\LegalDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro imutável dos aceites: uma linha por documento publicado no
 * momento do aceite, com o hash do texto, o contexto (contratação,
 * cadastro, dentro do app), a data e um hash do IP (nunca o IP em claro).
 * Aceite legal é separado do consentimento de marketing/cookies.
 */
final class LegalAcceptances
{
    /** @return list<array{id: string, type: string, title: string, version: int}> documentos aceitos */
    public function record(string $context, ?string $userId, ?string $intentId, Request $request): array
    {
        $documents = LegalDocument::query()->published()->orderBy('type')->get();
        $now = now();
        $ipHash = $request->ip() === null ? null : hash_hmac('sha256', $request->ip(), (string) config('app.key'));

        foreach ($documents as $document) {
            DB::table('legal.acceptances')->insert([
                'id' => (string) Str::uuid7(),
                'document_id' => $document->id,
                'body_hash' => $document->body_hash,
                'user_id' => $userId,
                'intent_id' => $intentId,
                'context' => $context,
                'accepted_at' => $now,
                'ip_hash' => $ipHash,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            ]);
        }

        return $documents->map(fn (LegalDocument $document): array => [
            'id' => $document->id,
            'type' => $document->type,
            'title' => $document->title,
            'version' => $document->version,
        ])->all();
    }

    /**
     * Aceites do titular: os feitos na conta e os da contratação que a criou.
     *
     * @return list<object>
     */
    public function forUser(string $userId): array
    {
        return DB::select(
            'select a.id, a.context, a.accepted_at, a.body_hash, d.type, d.title, d.version, d.effective_from
               from legal.acceptances a join legal.documents d on d.id = a.document_id
              where a.user_id = ? or a.intent_id in (select id from sales.checkout_intents where user_id = ?)
              order by a.accepted_at desc, d.type',
            [$userId, $userId],
        );
    }
}
