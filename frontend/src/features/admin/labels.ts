export const ACCOUNT_STATUS_LABELS: Record<string, string> = {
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
  'admin.account_viewed': 'Consulta de conta',
  'admin.account_status_changed': 'Situação da conta alterada',
}

const dateTime = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
const date = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short' })

export function formatDateTime(iso: string): string {
  return dateTime.format(new Date(iso))
}

export function formatDate(iso: string | null): string {
  return iso ? date.format(new Date(iso)) : '—'
}
