import { apiRequest } from '../../lib/api/http'
import type { Debt, DebtInput, DebtsOverview, Resource } from '../../lib/api/contracts'
import { profileUrl } from '../profileUrl'

const base = (profileId: string) => profileUrl(profileId, 'debts')

export function listDebts(profileId: string, month: string, signal?: AbortSignal) {
  return apiRequest<DebtsOverview>(base(profileId), { query: { month }, signal })
}

export async function fetchDebt(profileId: string, id: string, signal?: AbortSignal) {
  return (await apiRequest<Resource<Debt>>(`${base(profileId)}/${id}`, { signal })).data
}

export async function createDebt(profileId: string, input: DebtInput) {
  await apiRequest(base(profileId), { method: 'POST', body: input })
}

export async function updateDebt(
  profileId: string,
  id: string,
  input: Pick<DebtInput, 'description' | 'creditor'>,
) {
  await apiRequest(`${base(profileId)}/${id}`, { method: 'PUT', body: input })
}

export async function deleteDebt(profileId: string, id: string) {
  await apiRequest<undefined>(`${base(profileId)}/${id}`, { method: 'DELETE' })
}

export async function setInstallmentPaid(
  profileId: string,
  id: string,
  number: number,
  paid: boolean,
) {
  const response = await apiRequest<Resource<Debt>>(
    `${base(profileId)}/${id}/installments/${number}/payment`,
    { method: paid ? 'POST' : 'DELETE' },
  )
  return response.data
}
