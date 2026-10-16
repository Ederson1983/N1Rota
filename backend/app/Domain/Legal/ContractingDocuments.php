<?php

namespace App\Domain\Legal;

use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Legal\Models\LegalDocument;
use App\Http\ApiProblem;

/**
 * Documentos exigidos para contratar. Com provedor de pagamento real, a
 * contratação só abre com Termos de Uso, Política de Privacidade e Contrato
 * de Assinatura publicados (versões aprovadas no painel). Com o provedor
 * simulado (desenvolvimento), contrata-se com as versões que existirem.
 */
final class ContractingDocuments
{
    public const REQUIRED = ['terms_of_use', 'privacy_policy', 'subscription_contract'];

    /** @return list<string> tipos obrigatórios sem versão publicada */
    public function missing(): array
    {
        $published = LegalDocument::query()->published()->pluck('type')->all();

        return array_values(array_diff(self::REQUIRED, $published));
    }

    public function ensureReadyFor(PaymentGateway $gateway): void
    {
        if (! $gateway->isSimulated() && $this->missing() !== []) {
            throw new ApiProblem(
                503,
                'legal_documents_missing',
                'A contratação ainda não está disponível: os termos do serviço não foram publicados. Fale com a Nissitech.',
            );
        }
    }

    public function contract(): ?LegalDocument
    {
        return LegalDocument::query()->published()->where('type', 'subscription_contract')->first();
    }
}
