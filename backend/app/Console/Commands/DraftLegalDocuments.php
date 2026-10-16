<?php

namespace App\Console\Commands;

use App\Domain\Legal\Models\LegalDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carrega as minutas de resources/legal como RASCUNHOS no painel (Contratos e
 * termos), para revisão. Nunca aprova nem publica: esses atos são do
 * proprietário do painel. Idempotente: não cria nova versão se já existe uma
 * com o mesmo texto; se o arquivo mudou e há rascunho aberto, atualiza o rascunho.
 */
final class DraftLegalDocuments extends Command
{
    private const FILES = [
        'terms_of_use' => ['terms_of_use.md', 'Termos de Uso do N1Rota'],
        'privacy_policy' => ['privacy_policy.md', 'Política de Privacidade do N1Rota'],
        'subscription_contract' => ['subscription_contract.md', 'Contrato de Assinatura do N1Rota'],
    ];

    protected $signature = 'n1rota:legal:draft';

    protected $description = 'Carrega as minutas dos documentos legais como rascunhos para revisão (não publica)';

    public function handle(): int
    {
        foreach (self::FILES as $type => [$file, $title]) {
            $body = trim((string) file_get_contents(resource_path("legal/{$file}")));
            $hash = LegalDocument::hashBody($body);

            if (LegalDocument::query()->where('type', $type)->where('body_hash', $hash)->exists()) {
                $this->line("= {$title}: já carregado.");

                continue;
            }

            $draft = LegalDocument::query()->where('type', $type)->where('status', 'draft')->orderByDesc('version')->first();
            if ($draft !== null) {
                $draft->forceFill(['title' => $title, 'body' => $body, 'body_hash' => $hash])->save();
                $this->info("~ {$title}: rascunho v{$draft->version} atualizado.");

                continue;
            }

            DB::transaction(function () use ($type, $title, $body, $hash): void {
                DB::statement('select pg_advisory_xact_lock(hashtext(?))', ['legal.documents:'.$type]);
                $document = new LegalDocument([
                    'type' => $type,
                    'version' => (int) LegalDocument::query()->where('type', $type)->max('version') + 1,
                    'title' => $title,
                    'body' => $body,
                ]);
                $document->body_hash = $hash;
                $document->status = 'draft';
                $document->save();
                $this->info("+ {$title}: rascunho v{$document->version} criado.");
            });
        }

        $this->line('Minutas para revisão: aprovar e publicar são atos do proprietário no painel.');

        return self::SUCCESS;
    }
}
