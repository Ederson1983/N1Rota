import { apiRequest } from '../../lib/api/http'
import type {
  Earning,
  EarningInput,
  EarningsPage,
  MonthlySummary,
  Resource,
} from '../../lib/api/contracts'

const earningsPath = (profileId: string) => `/profiles/${encodeURIComponent(profileId)}/earnings`

export function listEarnings(
  profileId: string,
  month: string,
  page: number,
  signal?: AbortSignal,
): Promise<EarningsPage> {
  return apiRequest<EarningsPage>(earningsPath(profileId), {
    query: { month, page: String(page) },
    signal,
  })
}

export async function createEarning(profileId: string, input: EarningInput): Promise<Earning> {
  const response = await apiRequest<Resource<Earning>>(earningsPath(profileId), {
    method: 'POST',
    body: input,
  })
  return response.data
}

export async function updateEarning(
  profileId: string,
  earningId: string,
  input: EarningInput,
): Promise<Earning> {
  const response = await apiRequest<Resource<Earning>>(
    `${earningsPath(profileId)}/${encodeURIComponent(earningId)}`,
    { method: 'PUT', body: input },
  )
  return response.data
}

export async function deleteEarning(profileId: string, earningId: string): Promise<void> {
  await apiRequest<undefined>(`${earningsPath(profileId)}/${encodeURIComponent(earningId)}`, {
    method: 'DELETE',
  })
}

export async function fetchMonthlySummary(
  profileId: string,
  month: string,
  signal?: AbortSignal,
): Promise<MonthlySummary> {
  const response = await apiRequest<Resource<MonthlySummary>>(
    `/profiles/${encodeURIComponent(profileId)}/dashboard`,
    { query: { month }, signal },
  )
  return response.data
}
