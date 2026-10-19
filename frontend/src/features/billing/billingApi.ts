import { apiRequest } from '../../lib/api/http'
import type {
  BillingOverview,
  BillingPaymentMethod,
  BillingPixCode,
  BillingSubscription,
} from '../../lib/api/contracts'

export async function fetchBilling(signal?: AbortSignal): Promise<BillingOverview> {
  const response = await apiRequest<{ data: BillingOverview }>('/billing/subscription', { signal })
  return response.data
}

/** checkout_url: página de pagamento do provedor, quando ele usa uma (nula no simulado). */
export async function subscribe(
  planCode: string,
  acceptTerms: boolean,
  extra: { payment_method?: BillingPaymentMethod; document?: string } = {},
): Promise<BillingSubscription & { checkout_url: string | null }> {
  const response = await apiRequest<{
    data: BillingSubscription & { checkout_url: string | null }
  }>('/billing/subscription', {
    method: 'POST',
    body: { plan_code: planCode, accept_terms: acceptTerms, ...extra },
  })
  return response.data
}

/** Código Pix da cobrança pendente (provedor real, Pix mensal). */
export async function fetchPixCode(): Promise<BillingPixCode> {
  const response = await apiRequest<{ data: BillingPixCode }>('/billing/subscription/pix')
  return response.data
}

/** Cancelamento: agendado para o fim do período pago (ou imediato sem período pago). */
export async function cancelSubscription(): Promise<
  BillingSubscription & { outcome: 'scheduled' | 'canceled' }
> {
  const response = await apiRequest<{
    data: BillingSubscription & { outcome: 'scheduled' | 'canceled' }
  }>('/billing/subscription/cancellation', { method: 'POST', body: { confirm: true } })
  return response.data
}

export async function revokeCancellation(): Promise<BillingSubscription> {
  const response = await apiRequest<{ data: BillingSubscription }>(
    '/billing/subscription/cancellation',
    { method: 'DELETE' },
  )
  return response.data
}

/**
 * Troca de forma de pagamento a partir da próxima cobrança (sem cobrança extra).
 * checkout_url: fatura da próxima cobrança, onde o cartão é informado.
 */
export async function changePaymentMethod(
  paymentMethod: BillingPaymentMethod,
): Promise<BillingSubscription & { checkout_url: string | null }> {
  const response = await apiRequest<{
    data: BillingSubscription & { checkout_url: string | null }
  }>('/billing/subscription/payment-method', {
    method: 'PUT',
    body: { payment_method: paymentMethod, confirm: true },
  })
  return response.data
}

/** Direito de arrependimento: encerra agora e pede o estorno ao provedor. */
export async function withdrawSubscription(): Promise<BillingSubscription> {
  const response = await apiRequest<{ data: BillingSubscription }>(
    '/billing/subscription/withdrawal',
    {
      method: 'POST',
      body: { confirm: true },
    },
  )
  return response.data
}
