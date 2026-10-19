import { apiRequest } from '../../lib/api/http'
import type { Resource, User } from '../../lib/api/contracts'
import type { Attribution } from '../../lib/tracking/attribution'

export interface OfferPlan {
  code: string
  name: string
  description: string | null
  price_amount: string
  currency: string
  billing_interval: 'month' | 'year'
  is_test: boolean
}

export interface Offer {
  provider?: string | null
  plan: OfferPlan | null
  checkout_available: boolean
  simulated: boolean
  /** Versões publicadas que o comprador aceita ao continuar. */
  legal_documents?: { type: string; title: string; version: number }[]
  /** Contratação real exige Termos, Privacidade e Contrato publicados. */
  legal_ready?: boolean
}

export type IntentStatus =
  | 'identified'
  | 'checkout_open'
  | 'payment_pending'
  | 'payment_declined'
  | 'abandoned'
  | 'paid'
  | 'activated'
  | 'expired'
  | 'requires_review'

export interface CheckoutIntent {
  provider?: string | null
  commercial_registration?: boolean
  id: string
  status: IntentStatus
  plan: OfferPlan
  email_hint: string | null
  existing_account: boolean
  is_simulated: boolean
  checkout: { status: string; reusable: boolean; expires_at: string } | null
  purchase_event_id: string | null
  expires_at: string
  lead_event_id?: string | null
  /** Só em desenvolvimento: caixa de testes onde ficam todos os e-mails. */
  dev_mailbox_url?: string | null
}

export interface IdentifyInput {
  plan_code?: string
  name?: string
  email?: string
  attribution: Attribution
  consent: { analytics: boolean; advertising: boolean }
  /** Aceite explícito dos documentos legais (separado do consentimento de marketing). */
  accept_terms: boolean
}

export interface OpenedCheckout {
  checkout_url: string
  initiate_event_id: string
  expires_at: string
}

export interface SimulatedCheckout {
  reference: string
  status: string
  plan: Pick<OfferPlan, 'name' | 'price_amount' | 'currency' | 'billing_interval' | 'is_test'>
  return_path: string
  simulated: true
}

export type SimulatedOutcome = 'approve' | 'pending' | 'decline' | 'cancel'

export async function fetchOffer(planCode: string | null): Promise<Offer> {
  const response = await apiRequest<Resource<Offer>>('/sales/offer', {
    query: { plano: planCode ?? undefined },
  })
  return response.data
}

export async function identify(input: IdentifyInput): Promise<CheckoutIntent> {
  const response = await apiRequest<Resource<CheckoutIntent>>('/sales/intents', {
    method: 'POST',
    body: input,
  })
  return response.data
}

export async function fetchIntent(id: string, signal?: AbortSignal): Promise<CheckoutIntent> {
  const response = await apiRequest<Resource<CheckoutIntent>>(
    `/sales/intents/${encodeURIComponent(id)}`,
    { signal },
  )
  return response.data
}

export interface CheckoutPaymentInput {
  payment_method: 'credit_card' | 'pix'
  document: string
  accept_terms: true
}

export async function recoverCheckout(email: string): Promise<void> {
  await apiRequest('/sales/recover', { method: 'POST', body: { email } })
}

export async function openCheckout(
  id: string,
  payment?: CheckoutPaymentInput,
): Promise<OpenedCheckout> {
  const response = await apiRequest<Resource<OpenedCheckout>>(
    `/sales/intents/${encodeURIComponent(id)}/checkout`,
    {
      method: 'POST',
      body: payment,
    },
  )
  return response.data
}

export async function resendActivation(id: string): Promise<void> {
  await apiRequest(`/sales/intents/${encodeURIComponent(id)}/activation-resend`, { method: 'POST' })
}

export async function fetchSimulatedCheckout(reference: string): Promise<SimulatedCheckout> {
  const response = await apiRequest<Resource<SimulatedCheckout>>(
    `/sales/simulated-checkout/${encodeURIComponent(reference)}`,
  )
  return response.data
}

export async function completeSimulatedCheckout(
  reference: string,
  outcome: SimulatedOutcome,
): Promise<string> {
  const response = await apiRequest<Resource<{ return_path: string }>>(
    `/sales/simulated-checkout/${encodeURIComponent(reference)}/${outcome}`,
    { method: 'POST' },
  )
  return response.data.return_path
}

export async function inspectActivation(token: string): Promise<{ name: string; email: string }> {
  const response = await apiRequest<Resource<{ name: string; email: string }>>(
    '/activation/inspect',
    {
      method: 'POST',
      body: { token },
    },
  )
  return response.data
}

export async function activateAccount(
  token: string,
  password: string,
  passwordConfirmation: string,
): Promise<User> {
  const response = await apiRequest<Resource<User>>('/activation', {
    method: 'POST',
    body: { token, password, password_confirmation: passwordConfirmation },
  })
  return response.data
}
