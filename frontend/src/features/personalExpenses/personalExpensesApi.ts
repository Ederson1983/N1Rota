import { apiRequest } from '../../lib/api/http'
import type { PersonalExpenseInput, PersonalExpensesMonth } from '../../lib/api/contracts'
import { profileUrl } from '../profileUrl'

const base = (profileId: string) => profileUrl(profileId, 'personal-expenses')

export function listPersonalExpenses(profileId: string, month: string, signal?: AbortSignal) {
  return apiRequest<PersonalExpensesMonth>(base(profileId), { query: { month }, signal })
}

export async function savePersonalExpense(
  profileId: string,
  input: PersonalExpenseInput,
  id?: string,
) {
  await apiRequest(id ? `${base(profileId)}/${id}` : base(profileId), {
    method: id ? 'PUT' : 'POST',
    body: input,
  })
}

export async function deletePersonalExpense(profileId: string, id: string) {
  await apiRequest<undefined>(`${base(profileId)}/${id}`, { method: 'DELETE' })
}

export async function setPersonalExpensePaid(
  profileId: string,
  id: string,
  month: string,
  paid: boolean,
) {
  await apiRequest(`${base(profileId)}/${id}/payment`, {
    method: paid ? 'POST' : 'DELETE',
    ...(paid ? { body: { month } } : { query: { month } }),
  })
}
