import { apiRequest } from '../../lib/api/http'

/** Programa de Avaliação no painel (backend: AdminEvaluationController). */
export type EvaluationStatus = 'pending' | 'active' | 'expired' | 'revoked'
export type GrantKind = 'evaluation' | 'courtesy'
export type CourtesyMonths = 6 | 12 | null
export type ImmediateRevocationReason = 'fraud' | 'abuse' | 'security'

export interface CourtesyRevocationRow {
  id: string
  grant_id: string
  requested_by: string
  requested_by_name: string
  reason: string
  exception: ImmediateRevocationReason | null
  state: 'pending' | 'failed' | 'scheduled' | 'canceled' | 'executed' | 'expired'
  notification_status: 'pending' | 'failed' | 'sent'
  notification_attempts: number
  notice_at: string | null
  effective_at: string | null
  created_at: string
}

export interface EvaluationGrantRow {
  id: string
  user_id: string
  user_name: string
  user_email: string
  kind: GrantKind
  months: CourtesyMonths
  grant_reason: string | null
  days: number | null
  status: EvaluationStatus
  starts_at: string
  ends_at: string | null
  granted_by: string
  revoked_at: string | null
  revoked_by: string | null
  revoke_reason: string | null
  created_at: string
  feedback_versions: number
}

export interface EvaluationFeedbackRow {
  id: string
  grant_id: string
  user_name: string
  user_email: string
  version: number
  overall: number
  ease: number
  features: 'yes' | 'partial' | 'no'
  difficulties: string | null
  suggestions: string | null
  comment: string | null
  created_at: string
}

export interface EvaluationOverview {
  revocations?: CourtesyRevocationRow[]
  slots: { max: number; active: number; available: number }
  /** Cobrança habilitada: só então a concessão altera o acesso das contas. */
  access_enforced: boolean
  grants: EvaluationGrantRow[]
  feedback: EvaluationFeedbackRow[]
}

export interface EvaluationCandidate {
  user_id: string
  name: string
  email: string
  user_status: string
  email_verified: boolean
  created_at: string
  subscription_status: string
  has_paid_access: boolean
  has_open_subscription: boolean
  current_grant: {
    id: string
    kind: GrantKind
    status: EvaluationStatus
    ends_at: string | null
  } | null
  grants_count: number
}

export async function fetchEvaluationOverview(signal?: AbortSignal): Promise<EvaluationOverview> {
  return (await apiRequest<{ data: EvaluationOverview }>('/admin/evaluation', { signal })).data
}

export async function findEvaluationCandidate(email: string): Promise<EvaluationCandidate> {
  return (
    await apiRequest<{ data: EvaluationCandidate }>('/admin/evaluation/lookup', {
      query: { email },
    })
  ).data
}

export async function grantEvaluation(userId: string, days: 15 | 30): Promise<void> {
  await apiRequest('/admin/evaluation/grants', { method: 'POST', body: { user_id: userId, days } })
}

export async function grantCourtesy(
  userId: string,
  months: CourtesyMonths,
  reason: string,
): Promise<void> {
  await apiRequest('/admin/evaluation/grants', {
    method: 'POST',
    body: { user_id: userId, kind: 'courtesy', months, reason },
  })
}

export async function updateCourtesy(
  grantId: string,
  mode: 'renew' | 'change',
  months: CourtesyMonths,
  reason: string,
): Promise<void> {
  await apiRequest(`/admin/evaluation/grants/${grantId}`, {
    method: 'PUT',
    body: { mode, months, reason },
  })
}

export async function revokeEvaluation(
  grantId: string,
  reason: string,
  options?: { mode: 'notice' | 'immediate'; exception?: ImmediateRevocationReason },
): Promise<void> {
  await apiRequest(`/admin/evaluation/grants/${grantId}/revoke`, {
    method: 'POST',
    body: { reason, ...options },
  })
}

export async function cancelCourtesyRevocation(id: string, reason: string): Promise<void> {
  await apiRequest(`/admin/evaluation/revocations/${id}/cancel`, {
    method: 'POST',
    body: { reason },
  })
}
