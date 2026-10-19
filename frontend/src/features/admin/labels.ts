export const ACCOUNT_STATUS_LABELS: Record<string, string> = {
  pending_activation: 'Aguardando ativação comercial',
  active: 'Ativa',
  suspended: 'Suspensa',
  deletion_requested: 'Exclusão solicitada',
  deleted: 'Excluída',
}

export const SUBSCRIPTION_LABELS: Record<string, string> = {
  none: 'Sem assinatura',
  pending: 'Aguardando pagamento',
  active: 'Ativa',
  past_due: 'Pagamento pendente',
  suspended: 'Suspensa',
  canceled: 'Cancelada',
  expired: 'Encerrada',
}

export const AUDIT_ACTION_LABELS: Record<string, string> = {
  'admin.login': 'Login no painel',
  'admin.login_failed': 'Tentativa de login recusada',
  'admin.logout': 'Saída do painel',
  'admin.provisioned': 'Conta do painel criada (linha de comando)',
  'admin.access_recovered': 'Acesso ao painel recuperado (linha de comando)',
  'admin.account_viewed': 'Consulta de cliente',
  'admin.account_status_changed': 'Situação da conta alterada',
  'admin.subscription_viewed': 'Consulta de assinatura',
  'admin.subscription_cancel_requested': 'Cancelamento de assinatura',
  'admin.subscription_cancel_revoked': 'Cancelamento desfeito',
  'admin.subscription_simulated_event': 'Cenário simulado aplicado',
  'admin.subscription_reconciled': 'Assinatura reconciliada',
  'admin.finance_viewed': 'Consulta do financeiro',
  'admin.note_added': 'Observação registrada',
  'admin.plan_created': 'Plano criado',
  'admin.plan_updated': 'Plano editado',
  'admin.plan_status_changed': 'Situação do plano alterada',
  'admin.legal_draft_created': 'Rascunho de documento legal criado',
  'admin.legal_draft_updated': 'Rascunho de documento legal editado',
  'admin.legal_approved': 'Documento legal aprovado',
  'admin.legal_published': 'Documento legal publicado',
  'admin.evaluation_granted': 'Acesso de avaliação concedido',
  'admin.evaluation_revoked': 'Acesso de avaliação revogado',
}

export const TRANSACTION_LABELS: Record<string, string> = {
  pending: 'Pendente',
  succeeded: 'Aprovado',
  failed: 'Recusado',
  refunded: 'Estornado',
  canceled: 'Cancelada (não cobrada)',
}

export const ORIGIN_LABELS: Record<string, string> = {
  site: 'Página de vendas',
  app: 'Cadastro no app',
}

export const EVENT_REASON_LABELS: Record<string, string> = {
  cancel_requested: 'Cancelamento solicitado',
  cancel_revoked: 'Cancelamento desfeito',
  cancel_effective: 'Encerrada no fim do período pago',
  payment_method_changed: 'Forma de pagamento alterada',
  withdrawal: 'Desistência (arrependimento)',
  account_deletion: 'Exclusão da conta',
  payment_succeeded: 'Pagamento aprovado',
  payment_failed: 'Pagamento recusado',
  payment_pending: 'Pagamento pendente',
  payment_refunded: 'Estorno',
  payment_canceled: 'Cobrança excluída',
  subscription_canceled: 'Encerrada pelo provedor',
  subscription_suspended: 'Suspensa pelo provedor',
  subscription_expired: 'Expirada',
}

export const SOURCE_LABELS: Record<string, string> = {
  user: 'cliente',
  provider: 'provedor',
  admin: 'equipe',
  system: 'sistema',
}

export const SIMULATION_LABELS: Record<string, string> = {
  payment_succeeded: 'Aprovar pagamento (renovação)',
  payment_pending: 'Pagamento pendente',
  payment_failed: 'Recusar pagamento',
  payment_refunded: 'Estornar último pagamento',
  subscription_suspended: 'Suspender pelo provedor',
  duplicate_webhook: 'Entregar o mesmo evento duas vezes',
}

export const PLAN_STATUS_LABELS: Record<string, string> = {
  draft: 'Rascunho',
  active: 'Publicado',
  retired: 'Retirado',
}

export const LEGAL_STATUS_LABELS: Record<string, string> = {
  draft: 'Rascunho',
  approved: 'Aprovado',
  published: 'Publicado',
  retired: 'Substituído',
}

export const PRIVACY_TYPE_LABELS: Record<string, string> = {
  export: 'Cópia dos dados (arquivo)',
  access: 'Cópia dos dados (PDF)',
  deletion: 'Exclusão da conta',
}

export const PRIVACY_STATUS_LABELS: Record<string, string> = {
  pending_confirmation: 'Aguardando confirmação por e-mail',
  confirmed: 'Confirmada',
  completed: 'Concluída',
  canceled: 'Cancelada',
  expired: 'Expirada',
  received: 'Recebida',
  ready: 'Pronta',
}

export const INTERVAL_LABELS: Record<string, string> = { month: 'mensal', year: 'anual' }

/** Percentual vindo da API ("12.50"); nulo quando não há base de cálculo. */
export function formatPercent(value: string | null): string {
  return value === null ? '—' : `${value.replace('.', ',')}%`
}

export function formatMonthLabel(month: string): string {
  const [year, number] = month.split('-').map(Number)
  return new Intl.DateTimeFormat('pt-BR', { month: 'short', year: '2-digit' }).format(
    new Date(year, number - 1, 1),
  )
}

/** Rótulo curto do eixo do gráfico ("nov", "jan/26"). */
export function formatMonthAxis(month: string): string {
  const [year, number] = month.split('-').map(Number)
  const name = new Intl.DateTimeFormat('pt-BR', { month: 'short' })
    .format(new Date(year, number - 1, 1))
    .replace('.', '')
  return number === 1 ? `${name}/${String(year).slice(2)}` : name
}

const dateTime = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
const date = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short' })

export function formatDateTime(iso: string): string {
  return dateTime.format(new Date(iso))
}

const brasiliaDateTime = new Intl.DateTimeFormat('pt-BR', {
  dateStyle: 'short',
  timeStyle: 'short',
  timeZone: 'America/Sao_Paulo',
})

/** Data e hora no horário de Brasília, qualquer que seja o fuso do navegador. */
export function formatBrasiliaDateTime(iso: string): string {
  return `${brasiliaDateTime.format(new Date(iso))} (Brasília)`
}

export function formatDate(iso: string | null): string {
  return iso ? date.format(new Date(iso)) : '—'
}
