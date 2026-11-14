import { apiRequest } from '../../lib/api/http'

export interface AdminProfile {
  id: string
  name: string
  email: string
  role: 'viewer' | 'manager' | 'owner'
  role_label: string
  can_manage_accounts: boolean
  /** Permissões do papel (o servidor confere de novo em cada ação). */
  permissions: AdminPermission[]
  simulated_by_default: boolean
  /** Entrada pela Nissitech Central (sem senha local): nome lá e última conferência da concessão. */
  federated?: { central_name: string | null; grant_version: number; verified_at: string } | null
}

export type AdminPermission =
  | 'manage_accounts'
  | 'write_notes'
  | 'manage_subscriptions'
  | 'handle_privacy_requests'
  | 'manage_plans'
  | 'manage_legal_documents'
  | 'manage_evaluations'

export type AccountStatus =
  'active' | 'pending_activation' | 'suspended' | 'deletion_requested' | 'deleted'
export type SubscriptionFilter =
  'none' | 'pending' | 'active' | 'past_due' | 'suspended' | 'canceled' | 'expired'

export interface AdminAccount {
  id: string
  name: string
  email: string
  status: AccountStatus
  email_verified: boolean
  created_at: string
  subscription: {
    id: string | null
    status: SubscriptionFilter
    plan_code: string | null
    plan_name: string | null
    price_amount: string | null
    billing_interval: 'month' | 'year' | null
    current_period_end: string | null
    cancel_at: string | null
    is_simulated: boolean | null
  }
  origin: { channel: 'site' | 'app'; utm_source: string | null }
  open_privacy_requests: number
  deletion_requested: boolean
}

/** Só na ficha da conta (não vem na listagem). */
export interface AdminAccountContact {
  /** E.164 (+55...) ou null. */
  phone: string | null
  /** Link do WhatsApp, só para celular. */
  whatsapp_url: string | null
  last_seen_at: string | null
}

export interface AdminPrivacyRequest {
  id: string
  type: 'export' | 'access' | 'deletion'
  status: string
  created_at: string
  confirmed_at: string | null
  scheduled_for: string | null
  completed_at: string | null
  note: string | null
}

export interface AdminHistoryEntry {
  kind: 'transition' | 'payment'
  occurred_at: string
  from_status: string | null
  to_status: string | null
  source: string
  plan_code: string
  amount: string | null
  currency: string | null
  payment_status: string | null
  is_simulated: boolean
}

export interface Paginated<T> {
  data: T[]
  meta: { current_page: number; last_page: number; total: number }
}

export interface AccountFilters {
  search?: string
  status?: string
  subscription?: string
  origin?: string
  plan?: string
  page?: string
}

export interface AuditEntry {
  id: string
  action: string
  admin_name: string | null
  target_type: string | null
  target_id: string | null
  details: Record<string, unknown>
  ip_address: string | null
  created_at: string
}

export async function adminLogin(email: string, password: string): Promise<AdminProfile> {
  const response = await apiRequest<{ data: AdminProfile }>('/admin/auth/login', {
    method: 'POST',
    body: { email, password },
  })
  return response.data
}

export async function adminLogout(): Promise<void> {
  await apiRequest<undefined>('/admin/auth/logout', { method: 'POST' })
}

export async function fetchAdminProfile(): Promise<AdminProfile> {
  return (await apiRequest<{ data: AdminProfile }>('/admin/me')).data
}

export function fetchAccounts(filters: AccountFilters, signal?: AbortSignal) {
  return apiRequest<Paginated<AdminAccount>>('/admin/accounts', { query: { ...filters }, signal })
}

export async function fetchAccount(id: string, signal?: AbortSignal) {
  const response = await apiRequest<{
    data: AdminAccount &
      AdminAccountContact & {
        history: AdminHistoryEntry[]
        privacy_requests: AdminPrivacyRequest[]
      }
  }>(`/admin/accounts/${encodeURIComponent(id)}`, { signal })
  return response.data
}

export async function changeAccountStatus(
  id: string,
  status: 'active' | 'suspended',
  reason: string,
) {
  await apiRequest<unknown>(`/admin/accounts/${encodeURIComponent(id)}/status`, {
    method: 'PUT',
    body: { status, reason },
  })
}

export function fetchAudit(page: number, signal?: AbortSignal) {
  return apiRequest<Paginated<AuditEntry>>('/admin/audit', {
    query: { page: String(page) },
    signal,
  })
}

export interface FunnelEventTotal {
  count: number
  value: string
}

export interface AdminFunnel {
  window_days: number
  simulated: boolean
  gateway: { name: string; simulated: boolean } | null
  tracking: {
    meta_pixel: boolean
    meta_capi: boolean
    google_tag: boolean
    google_server_upload: boolean
  }
  events: Partial<Record<string, FunnelEventTotal>>
  cohort: {
    identified: number
    checkout_started: number
    paid: number
    activated: number
    declined: number
    pending: number
    abandoned_or_expired: number
    requires_review: number
  }
  by_source: {
    source: string
    campaign: string
    identified: number
    checkout_started: number
    purchases: number
    revenue: string
  }[]
  /** Cadastros gratuitos por campanha (evento agregado, sem vínculo com contas). */
  signups_by_source: {
    source: string
    medium: string
    campaign: string
    signups: number
  }[]
  recent_financial_events: {
    event: string
    value: string | null
    currency: string | null
    utm_source: string | null
    utm_campaign: string | null
    is_simulated: boolean
    occurred_at: string
  }[]
  conversion_dispatches: { platform: string; status: string; count: number }[]
}

export async function fetchAdminFunnel(days: number, simulated: boolean, signal?: AbortSignal) {
  return (
    await apiRequest<{ data: AdminFunnel }>('/admin/funnel', {
      query: { dias: String(days), simulados: simulated ? '1' : undefined },
      signal,
    })
  ).data
}

/** Acesso pela Nissitech Central: disponível neste ambiente? */
export async function fetchSsoStatus(): Promise<boolean> {
  return (await apiRequest<{ data: { enabled: boolean } }>('/admin/sso/status')).data.enabled
}

/** Pedido de vínculo pendente (primeira entrada de uma pessoa da Central). */
export async function fetchSsoPending(): Promise<{
  name: string | null
  expires_at: string
} | null> {
  return (
    await apiRequest<{ data: { name: string | null; expires_at: string } | null }>(
      '/admin/sso/pending',
    )
  ).data
}

/** Confirma, uma única vez, a conta local do painel para a pessoa da Central. */
export async function linkSsoIdentity(email: string, password: string): Promise<string> {
  return (
    await apiRequest<{ data: { destination: string } }>('/admin/sso/link', {
      method: 'POST',
      body: { email, password },
    })
  ).data.destination
}

/** Início do acesso pela Central (navegação de página, não chamada da API). */
export const SSO_START_URL = '/api/v1/admin/sso/start?destino=%2Fadmin'
