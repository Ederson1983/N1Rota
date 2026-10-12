import { apiRequest } from '../../lib/api/http'
import type { MeiOverview, MeiRecordInput } from '../../lib/api/contracts'

export async function fetchMei(year: number, signal?: AbortSignal) {
  const response = await apiRequest<{ data: MeiOverview }>('/mei', {
    query: { year: String(year) },
    signal,
  })
  return response.data
}

export async function saveMeiRecord(month: string, input: MeiRecordInput) {
  await apiRequest(`/mei/${month}`, { method: 'PUT', body: input })
}

export async function deleteMeiRecord(month: string) {
  await apiRequest<undefined>(`/mei/${month}`, { method: 'DELETE' })
}

export async function saveMeiLimit(annualLimit: string | null) {
  await apiRequest('/mei/limit', { method: 'PUT', body: { annual_limit: annualLimit } })
}
