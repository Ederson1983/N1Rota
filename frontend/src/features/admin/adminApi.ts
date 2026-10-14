import { apiRequest } from '../../lib/api/http'

export interface AdminProfile {
  id: string
  name: string
  email: string
  role: 'viewer' | 'manager'
  can_manage_accounts: boolean
}

export type AccountStatus = 'active' | 'suspended' | 'deletion_requested' | 'deleted'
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
    status: SubscriptionFilter
    plan_code: string | null
    current_period_end: string | null
    is_simulated: boolean | null
  }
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
  page?: string
}

export interface BillingOverviewAdmin {
  window_days: number
  billing_enforced: boolean
  gateway: { name: string; simulated: boolean } | null
  indicators: {
    accounts: number
    accounts_by_status: Record<string, number>
    subscriptions_by_status: Record<string, number>
    simulated_subscriptions: number
    payments_since: {
      succeeded_count: number
      succeeded_amount: number | string
      failed_count: number
      refunded_count: number
    }
    simulated_payments_since: number
  }
  plans: {
    code: string
    name: string
    price_amount: string
    currency: string
    billing_interval: 'month' | 'year'
    status: 'draft' | 'active' | 'retired'
  }[]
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
  const response = await apiRequest<{ data: AdminAccount & { history: AdminHistoryEntry[] } }>(
    `/admin/accounts/${encodeURIComponent(id)}`,
    { signal },
  )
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

export async function fetchAdminBilling(signal?: AbortSignal) {
  return (await apiRequest<{ data: BillingOverviewAdmin }>('/admin/billing', { signal })).data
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
