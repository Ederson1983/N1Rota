import { apiRequest } from '../../lib/api/http'
import type { BillingOverview, BillingSubscription } from '../../lib/api/contracts'

export async function fetchBilling(signal?: AbortSignal): Promise<BillingOverview> {
  const response = await apiRequest<{ data: BillingOverview }>('/billing/subscription', { signal })
  return response.data
}

export async function subscribe(planCode: string): Promise<BillingSubscription> {
  const response = await apiRequest<{ data: BillingSubscription }>('/billing/subscription', {
    method: 'POST',
    body: { plan_code: planCode },
  })
  return response.data
}
