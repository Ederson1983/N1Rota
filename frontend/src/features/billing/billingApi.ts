import { apiRequest } from '../../lib/api/http'
import type { BillingOverview, BillingSubscription } from '../../lib/api/contracts'

export async function fetchBilling(signal?: AbortSignal): Promise<BillingOverview> {
  const response = await apiRequest<{ data: BillingOverview }>('/billing/subscription', { signal })
  return response.data
}

/** checkout_url: página de pagamento do provedor, quando ele usa uma (nula no simulado). */
export async function subscribe(
  planCode: string,
): Promise<BillingSubscription & { checkout_url: string | null }> {
  const response = await apiRequest<{
    data: BillingSubscription & { checkout_url: string | null }
  }>('/billing/subscription', {
    method: 'POST',
    body: { plan_code: planCode },
  })
  return response.data
}
