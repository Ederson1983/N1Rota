import { apiRequest } from '../../lib/api/http'
import type { Paginated } from './adminApi'

/** Filtros comuns: período (datas inclusivas), universo simulado × real, plano e origem. */
export interface PeriodFilters {
  de?: string
  ate?: string
  simulados?: string
  plano?: string
  origem?: string
  status?: string
  page?: string
}

export type SubscriptionStatus =
  'pending' | 'active' | 'past_due' | 'suspended' | 'canceled' | 'expired'

export interface Money {
  count: number
  amount: string
}

export interface CommercialOverview {
  filters: {
    from: string
    to: string
    simulated: boolean
    plan: string | null
    origin: string | null
  }
  gateway: { name: string; simulated: boolean } | null
  /** Motoristas distintos: atividade nos últimos 5 min e desde 00h de Brasília. */
  activity: { active_now: number; active_today: number }
  billing_enforced: boolean
  customers: {
    accounts: number
    subscribers_by_status: Record<SubscriptionStatus, number>
    new_subscribers: number
    reactivated: number
    paying_at_start: number
    paying_at_end: number
    cancellations_requested: number
    cancellations_effective: number
  }
  mrr: {
    current: string
    start: string
    end: string
    movement: {
      new: string
      reactivation: string
      expansion: string
      contraction: string
      churned: string
    }
    evolution: { month: string; mrr: string }[]
  }
  churn: {
    customer_rate: string | null
    gross_revenue_rate: string | null
    net_revenue_rate: string | null
  }
  revenue: {
    charges_count: number
    received: Money
    pending: Money
    declined: Money
    refunded: Money
    net_received: string
  }
  conversion: { identified: number; paid: number; rate: string | null }
  alerts: { level: 'info' | 'warning' | 'danger'; code: string; message: string }[]
}

export interface AdminSubscription {
  id: string
  customer: { id: string | null; name: string | null; email: string | null }
  plan: { code: string; name: string }
  status: SubscriptionStatus
  provider: string
  is_simulated: boolean
  provider_subscription_ref: string | null
  price_amount: string
  currency: string
  billing_interval: 'month' | 'year'
  current_period_start: string | null
  current_period_end: string | null
  cancel_requested_at: string | null
  cancel_at: string | null
  cancel_source: string | null
  canceled_at: string | null
  created_at: string
  last_payment: { status: string; occurred_at: string | null } | null
  pending_payments: number
}

export interface AdminSubscriptionDetail extends AdminSubscription {
  history: {
    from_status: SubscriptionStatus | null
    to_status: SubscriptionStatus
    source: string
    reason: string | null
    monthly_amount: string | null
    occurred_at: string
  }[]
  transactions: {
    id: string
    provider_reference: string | null
    amount: string
    currency: string
    status: string
    failure_reason: string | null
    is_simulated: boolean
    occurred_at: string
  }[]
  webhooks: {
    event_type: string
    status: string
    note: string | null
    received_at: string
    processed_at: string | null
  }[]
  simulations: string[]
}

export interface FinanceReport {
  filters: CommercialOverview['filters'] & { status: string | null }
  summary: CommercialOverview['revenue']
  by_plan: {
    plan_code: string
    plan_name: string
    paid_count: number
    paid_amount: string
    refunded_amount: string
  }[]
  by_month: { month: string; paid_amount: string; refunded_amount: string; failed_count: number }[]
  transactions: {
    id: string
    subscription_id: string
    customer_name: string | null
    customer_email: string | null
    plan_code: string
    provider: string
    is_simulated: boolean
    provider_reference: string | null
    amount: string
    currency: string
    status: string
    failure_reason: string | null
    occurred_at: string
  }[]
  webhook_issues: {
    id: string
    provider: string
    event_type: string
    status: string
    note: string | null
    received_at: string
  }[]
  /** Divergências entre assinaturas, cobranças e eventos (a rotina só aponta). */
  reconciliation: { code: string; label: string; subscription_id: string | null; detail: string }[]
}

export interface AdminPlan {
  id: string
  code: string
  name: string
  description: string | null
  price_amount: string
  currency: string
  billing_interval: 'month' | 'year'
  status: 'draft' | 'active' | 'retired'
  is_test: boolean
  created_at: string | null
  subscriptions?: { total: number; open: number; paying: number }
  price_history?: {
    price_amount: string
    currency: string
    billing_interval: string
    valid_from: string
    valid_to: string | null
  }[]
}

export interface AdminNote {
  id: string
  body: string
  author: string
  created_at: string
}

export type LegalType = 'terms_of_use' | 'privacy_policy' | 'subscription_contract'

export interface LegalDocumentSummary {
  id: string
  type: LegalType
  type_label: string
  version: number
  title: string
  status: 'draft' | 'approved' | 'published' | 'retired'
  body_hash: string
  effective_from: string | null
  approved_at: string | null
  approval_note: string | null
  published_at: string | null
  retired_at: string | null
  created_at: string | null
  acceptances?: number
  body?: string
}

/** Categoria de retenção: prazo configurado no ambiente e proposta ainda não decidida. */
export interface RetentionCategory {
  key: string
  label: string
  data: string
  configured_days: number | null
  proposal: string
  basis: string
  automatic: boolean
}

export interface AdminSettings {
  environment: string
  me: { name: string; role: string; role_label: string; permissions: string[] }
  billing: {
    gateway: { name: string; simulated: boolean } | null
    enforced: boolean
    real_provider_integrated: boolean
  }
  mail: { driver: string; local_catcher: boolean; from_address: string; support_email: string }
  tracking: {
    meta_pixel: boolean
    meta_capi: boolean
    google_tag: boolean
    google_server_upload: boolean
  }
  privacy: {
    erase_after_days: number | null
    auto_erase: boolean
    retention: RetentionCategory[]
  }
  team: {
    name: string
    email: string
    role: string
    status: string
    last_login_at: string | null
  }[]
}

const clean = (query: object) =>
  Object.fromEntries(
    Object.entries(query).filter(([, value]) => value !== undefined && value !== ''),
  ) as Record<string, string>

export async function fetchOverview(filters: PeriodFilters, signal?: AbortSignal) {
  return (
    await apiRequest<{ data: CommercialOverview }>('/admin/overview', {
      query: clean(filters),
      signal,
    })
  ).data
}

export function fetchSubscriptions(
  filters: { status?: string; plano?: string; simulados?: string; busca?: string; page?: string },
  signal?: AbortSignal,
) {
  return apiRequest<Paginated<AdminSubscription>>('/admin/subscriptions', {
    query: clean(filters),
    signal,
  })
}

export async function fetchSubscription(id: string, signal?: AbortSignal) {
  return (
    await apiRequest<{ data: AdminSubscriptionDetail }>(
      `/admin/subscriptions/${encodeURIComponent(id)}`,
      { signal },
    )
  ).data
}

export async function cancelSubscriptionAsAdmin(
  id: string,
  mode: 'period_end' | 'immediate',
  reason: string,
) {
  return (
    await apiRequest<{ data: AdminSubscription & { outcome: string } }>(
      `/admin/subscriptions/${encodeURIComponent(id)}/cancellation`,
      { method: 'POST', body: { mode, reason } },
    )
  ).data
}

export async function revokeCancellationAsAdmin(id: string, reason: string) {
  await apiRequest<unknown>(`/admin/subscriptions/${encodeURIComponent(id)}/cancellation`, {
    method: 'DELETE',
    body: { reason },
  })
}

export async function simulateEvent(id: string, event: string) {
  return (
    await apiRequest<{ data: AdminSubscription & { outcomes: string[] } }>(
      `/admin/subscriptions/${encodeURIComponent(id)}/simulate`,
      { method: 'POST', body: { event } },
    )
  ).data
}

export async function reconcileSubscription(id: string) {
  return (
    await apiRequest<{
      data: AdminSubscription & {
        reconciliation: { actions: string[]; inbox: { status: string; total: number }[] }
      }
    }>(`/admin/subscriptions/${encodeURIComponent(id)}/reconcile`, { method: 'POST' })
  ).data
}

export function fetchFinance(filters: PeriodFilters, signal?: AbortSignal) {
  return apiRequest<{ data: FinanceReport; meta: Paginated<unknown>['meta'] }>('/admin/finance', {
    query: clean(filters),
    signal,
  })
}

export async function fetchNotes(
  targetType: 'account' | 'subscription',
  targetId: string,
  signal?: AbortSignal,
) {
  return (
    await apiRequest<{ data: AdminNote[] }>('/admin/notes', {
      query: { target_type: targetType, target_id: targetId },
      signal,
    })
  ).data
}

export async function addNote(
  targetType: 'account' | 'subscription',
  targetId: string,
  body: string,
) {
  return (
    await apiRequest<{ data: AdminNote }>('/admin/notes', {
      method: 'POST',
      body: { target_type: targetType, target_id: targetId, body },
    })
  ).data
}

export async function fetchPlans(signal?: AbortSignal) {
  return apiRequest<{ data: AdminPlan[]; meta: { test_plans_allowed: boolean } }>('/admin/plans', {
    signal,
  })
}

export async function createPlan(plan: {
  code: string
  name: string
  description: string
  price_amount: string
  billing_interval: 'month' | 'year'
  is_test: boolean
}) {
  return (await apiRequest<{ data: AdminPlan }>('/admin/plans', { method: 'POST', body: plan }))
    .data
}

export async function updatePlan(
  id: string,
  plan: { name: string; description: string; price_amount: string },
) {
  return (
    await apiRequest<{ data: AdminPlan }>(`/admin/plans/${id}`, { method: 'PUT', body: plan })
  ).data
}

export async function changePlanStatus(
  id: string,
  status: AdminPlan['status'],
  confirmPrice?: string,
) {
  return (
    await apiRequest<{ data: AdminPlan }>(`/admin/plans/${id}/status`, {
      method: 'PUT',
      body: { status, confirm_price: confirmPrice },
    })
  ).data
}

export async function fetchLegalDocuments(signal?: AbortSignal) {
  return (
    await apiRequest<{
      data: {
        types: { type: LegalType; label: string; published: LegalDocumentSummary | null }[]
        documents: LegalDocumentSummary[]
      }
    }>('/admin/legal-documents', { signal })
  ).data
}

export async function fetchLegalDocument(id: string, signal?: AbortSignal) {
  return (
    await apiRequest<{ data: LegalDocumentSummary }>(`/admin/legal-documents/${id}`, { signal })
  ).data
}

export async function saveLegalDraft(
  id: string | null,
  draft: { type?: LegalType; title: string; body: string; effective_from: string },
) {
  return (
    await apiRequest<{ data: LegalDocumentSummary }>(
      id ? `/admin/legal-documents/${id}` : '/admin/legal-documents',
      {
        method: id ? 'PUT' : 'POST',
        body: { ...draft, effective_from: draft.effective_from || null },
      },
    )
  ).data
}

export async function approveLegalDocument(id: string, note: string) {
  return (
    await apiRequest<{ data: LegalDocumentSummary }>(`/admin/legal-documents/${id}/approve`, {
      method: 'POST',
      body: { reviewed: true, note: note || null },
    })
  ).data
}

export async function publishLegalDocument(id: string) {
  return (
    await apiRequest<{ data: LegalDocumentSummary }>(`/admin/legal-documents/${id}/publish`, {
      method: 'POST',
    })
  ).data
}

export async function fetchSettings(signal?: AbortSignal) {
  return (await apiRequest<{ data: AdminSettings }>('/admin/settings', { signal })).data
}
