# ADR-0009 — Painel administrativo Nissitech e direitos do titular

Status: aceita (Sprint 05).

## Painel

- **Identidade própria.** `core.admin_users` e o guard `admin` (sessão por cookie) não pertencem a
  nenhum tenant. Uma sessão de motorista não entra no painel e uma sessão de administrador não entra
  nas rotas dos motoristas.
- **Menor privilégio.**
  - Papel `viewer`: consulta contas, assinaturas, indicadores e auditoria.
  - Papel `manager`: também suspende e reativa contas, sempre com motivo.
  - Não existe senha fixa: `n1rota:admin:create` gera uma senha aleatória e a exibe uma única vez.
- **Sem dados financeiros.** O painel lê dados de vários tenants apenas por funções `SECURITY DEFINER`
  do schema `admin`. Elas devolvem identificação, situação e assinatura, nunca lançamentos. As tabelas
  de tenant continuam sob RLS forçado.
- **Auditoria.** `core.admin_audit_log` é append-only para a role de runtime. Registra login, falhas
  de login, consultas de conta e alterações de situação.

## Direitos do titular (LGPD)

- **Exportação.** JSON com todas as tabelas de tenant protegidas por RLS, lidas sob o tenant do
  titular, mais os dados da conta. Fica registrada em `core.privacy_requests`.
- **Exclusão.** Exige senha atual e link de confirmação por e-mail (o banco guarda só o hash do token).
  A confirmação encerra o acesso na hora (status `deletion_requested`).
- **Retenção.** Sem `N1ROTA_DELETION_ERASE_AFTER_DAYS`, nada é apagado automaticamente. Com o prazo
  definido, `n1rota:privacy:process-deletions`:
  - apaga os dados financeiros e de veículo do tenant;
  - preserva os registros de cobrança;
  - anonimiza a identidade.

  O apagamento é irreversível; por isso, mesmo com prazo, o agendador só apaga com
  `N1ROTA_PRIVACY_AUTO_ERASE=true` (decisão explícita da empresa). Sem ela, relata o que venceu; a
  execução manual exige `--confirmar`, e `--simular` lista sem apagar.
- **Política de retenção (proposta, não decidida).** `App\Domain\Privacy\RetentionPolicy` cataloga as
  categorias (conta excluída, cobrança, aceites, registros de acesso/auditoria, atribuição de campanha)
  com o prazo em vigor e uma proposta para decisão com jurídico e contador; o painel mostra a tabela em
  Configurações. Nenhuma proposta vale até ser configurada; sem prazo, o dado é preservado.
- **Core.** A role de runtime não tem `DELETE` em usuários, tenants, vínculos nem administradores.

Pendências jurídicas: prazos de retenção, canal do encarregado (DPO) e revisão dos textos.
