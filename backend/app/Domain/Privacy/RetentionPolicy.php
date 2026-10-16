<?php

namespace App\Domain\Privacy;

/**
 * Catálogo das categorias de dados com prazo de retenção. As propostas são
 * SUGESTÕES para a decisão da empresa (com o jurídico/contador): nenhum
 * prazo jurídico é assumido aqui. Só o que está configurado no ambiente vale.
 *
 * Apagamento irreversível automático exige, além do prazo, a autorização
 * explícita N1ROTA_PRIVACY_AUTO_ERASE=true; sem ela, as rotinas apenas
 * relatam o que seria apagado.
 */
final class RetentionPolicy
{
    /**
     * @return list<array{key: string, label: string, data: string, configured_days: int|null, proposal: string, basis: string, automatic: bool}>
     */
    public static function categories(): array
    {
        return [
            [
                'key' => 'account_after_deletion',
                'label' => 'Conta excluída pelo titular',
                'data' => 'Lançamentos financeiros, perfil e identificação (anonimizada) após exclusão confirmada.',
                'configured_days' => config('n1rota.privacy.erase_after_days'),
                'proposal' => '30 dias após a confirmação (janela para erros e ciclo de backups).',
                'basis' => 'LGPD, art. 16 — eliminação ao fim do tratamento; prazo a decidir.',
                'automatic' => self::autoEraseAllowed(),
            ],
            [
                'key' => 'billing_records',
                'label' => 'Registros de cobrança',
                'data' => 'Assinaturas, transações e eventos do provedor de pagamento.',
                'configured_days' => null,
                'proposal' => '5 anos após o pagamento (guarda fiscal usual — confirmar com o contador).',
                'basis' => 'Obrigação legal/fiscal (LGPD, art. 16, I); preservados até decisão.',
                'automatic' => false,
            ],
            [
                'key' => 'legal_acceptances',
                'label' => 'Aceites de termos e contratos',
                'data' => 'Versão aceita, data, endereço IP e navegador do aceite.',
                'configured_days' => null,
                'proposal' => 'Enquanto a conta existir + 5 anos (prazo de reclamação do CDC, art. 27 — confirmar).',
                'basis' => 'Exercício regular de direitos (LGPD, art. 7º, VI); preservados até decisão.',
                'automatic' => false,
            ],
            [
                'key' => 'access_and_audit_logs',
                'label' => 'Registros de acesso e auditoria',
                'data' => 'Logins, ações do painel administrativo e trilha de auditoria.',
                'configured_days' => null,
                'proposal' => 'Mínimo de 6 meses (Marco Civil, art. 15); sugestão de 1 ano.',
                'basis' => 'Marco Civil da Internet, art. 15; preservados até decisão.',
                'automatic' => false,
            ],
            [
                'key' => 'sales_attribution',
                'label' => 'Atribuição de campanhas',
                'data' => 'UTMs e identificadores de clique das intenções de contratação.',
                'configured_days' => (int) config('n1rota.sales.attribution_retention_days'),
                'proposal' => '180 dias (valor atual).',
                'basis' => 'Minimização; apagamento parcial dos campos de campanha (n1rota:sales:maintain).',
                'automatic' => true,
            ],
        ];
    }

    public static function autoEraseAllowed(): bool
    {
        return config('n1rota.privacy.auto_erase') === true;
    }
}
