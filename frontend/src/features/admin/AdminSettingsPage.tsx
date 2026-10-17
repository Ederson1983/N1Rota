import { useCallback } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { fetchSettings } from './commercialApi'
import { Fact } from './AdminShared'
import { useAdminResource } from './adminHooks'
import { formatDateTime } from './labels'
import styles from './AdminPages.module.css'

const ROLE_LABELS: Record<string, string> = {
  viewer: 'Consulta',
  manager: 'Gestor',
  owner: 'Proprietário',
}
const PERMISSION_LABELS: Record<string, string> = {
  manage_accounts: 'Suspender e reativar contas',
  write_notes: 'Registrar observações',
  manage_subscriptions: 'Cancelar assinaturas e aplicar cenários simulados',
  handle_privacy_requests: 'Atender pedidos de privacidade',
  manage_plans: 'Criar e publicar planos',
  manage_legal_documents: 'Aprovar e publicar contratos e termos',
  manage_evaluations: 'Conceder e revogar acessos do Programa de Avaliação',
}

const yesNo = (value: boolean) => (value ? 'Ligado' : 'Desligado')

/** Configurações em vigor neste ambiente (somente leitura, sem segredos). */
export function AdminSettingsPage() {
  const loader = useCallback((signal: AbortSignal) => fetchSettings(signal), [])
  const resource = useAdminResource(loader)
  const data = resource.data

  return (
    <>
      <PageHeader
        title="Configurações"
        subtitle="O que está ligado neste ambiente e o que falta para operar"
      />
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {data && (
        <div className={styles.stack}>
          <Alert tone="info">
            Estas configurações vêm do ambiente do servidor e não são alteradas pelo painel. Nenhuma
            senha ou chave é exibida.
          </Alert>
          <div className={styles.columns}>
            <Card title="Pagamentos" titleId="settings-billing-title">
              <dl className={styles.facts}>
                <Fact label="Ambiente">{data.environment}</Fact>
                <Fact label="Provedor de pagamento">
                  {data.billing.gateway
                    ? `${data.billing.gateway.name}${data.billing.gateway.simulated ? ' (simulado)' : ''}`
                    : 'Nenhum'}
                </Fact>
                <Fact label="Cobrança exigida dos motoristas">{yesNo(data.billing.enforced)}</Fact>
                <Fact label="Provedor real integrado">
                  {data.billing.real_provider_integrated ? 'Sim' : 'Não — depende de contratação'}
                </Fact>
              </dl>
            </Card>
            <Card title="E-mail e atendimento" titleId="settings-mail-title">
              <dl className={styles.facts}>
                <Fact label="Envio de e-mails">
                  {data.mail.local_catcher
                    ? `${data.mail.driver} (caixa local de testes)`
                    : data.mail.driver}
                </Fact>
                <Fact label="Remetente">{data.mail.from_address}</Fact>
                <Fact label="Contato de suporte">{data.mail.support_email}</Fact>
              </dl>
              <p className={styles.muted}>
                O contato de suporte é o endereço exibido aos clientes; o remetente dos e-mails do
                sistema é configurado à parte.
              </p>
            </Card>
          </div>
          <div className={styles.columns}>
            <Card title="Medição de campanhas" titleId="settings-tracking-title">
              <dl className={styles.facts}>
                <Fact label="Meta Pixel">{yesNo(data.tracking.meta_pixel)}</Fact>
                <Fact label="Meta Conversions API">{yesNo(data.tracking.meta_capi)}</Fact>
                <Fact label="Google Ads (tag)">{yesNo(data.tracking.google_tag)}</Fact>
                <Fact label="Google Ads (envio do servidor)">
                  {yesNo(data.tracking.google_server_upload)}
                </Fact>
              </dl>
            </Card>
            <Card title="Privacidade" titleId="settings-privacy-title">
              <dl className={styles.facts}>
                <Fact label="Apagamento após exclusão confirmada">
                  {data.privacy.erase_after_days === null
                    ? 'Prazo de retenção não definido (nada é apagado)'
                    : `${data.privacy.erase_after_days} dia(s)`}
                </Fact>
                <Fact label="Apagamento automático">
                  {data.privacy.auto_erase
                    ? 'Autorizado (N1ROTA_PRIVACY_AUTO_ERASE)'
                    : 'Não autorizado — a rotina apenas relata'}
                </Fact>
              </dl>
            </Card>
          </div>
          <Card title="Política de retenção" titleId="settings-retention-title">
            <p className={styles.muted}>
              Propostas para decisão da empresa com o jurídico e o contador. Só vale o prazo
              configurado no ambiente; sem prazo, nada é apagado.
            </p>
            <div className={styles.tableWrap}>
              <table className={styles.table}>
                <thead>
                  <tr>
                    <th scope="col">Categoria</th>
                    <th scope="col">Prazo em vigor</th>
                    <th scope="col">Proposta (não decidida)</th>
                  </tr>
                </thead>
                <tbody>
                  {data.privacy.retention.map((category) => (
                    <tr key={category.key}>
                      <td>
                        {category.label}
                        <small>{category.data}</small>
                      </td>
                      <td>
                        {category.configured_days === null
                          ? 'Não definido — preservado'
                          : `${category.configured_days} dia(s)${category.automatic ? '' : ' (sem apagamento automático)'}`}
                      </td>
                      <td>
                        {category.proposal}
                        <small>{category.basis}</small>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Card>
          <Card title="Equipe do painel" titleId="settings-team-title">
            <p className={styles.muted}>
              Você: {data.me.name} · {data.me.role_label}. Permissões:{' '}
              {data.me.permissions.length === 0
                ? 'somente consulta'
                : data.me.permissions
                    .map((permission) => PERMISSION_LABELS[permission] ?? permission)
                    .join('; ')}
              .
            </p>
            <div className={styles.tableWrap}>
              <table className={styles.table}>
                <thead>
                  <tr>
                    <th scope="col">Nome</th>
                    <th scope="col">Papel</th>
                    <th scope="col">Situação</th>
                    <th scope="col">Último acesso</th>
                  </tr>
                </thead>
                <tbody>
                  {data.team.map((member) => (
                    <tr key={member.email}>
                      <td>
                        {member.name}
                        <small>{member.email}</small>
                      </td>
                      <td>{ROLE_LABELS[member.role] ?? member.role}</td>
                      <td>{member.status === 'active' ? 'Ativo' : 'Desativado'}</td>
                      <td>{member.last_login_at ? formatDateTime(member.last_login_at) : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <p className={styles.muted}>
              Contas do painel são criadas e recuperadas pela linha de comando do servidor
              (n1rota:admin:provision).
            </p>
          </Card>
        </div>
      )}
    </>
  )
}
