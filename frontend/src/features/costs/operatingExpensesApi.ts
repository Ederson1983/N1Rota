import { apiRequest } from '../../lib/api/http'
import type {
  OperatingExpense,
  OperatingExpenseCategory,
  OperatingExpenseInput,
  OperatingExpensesPage,
  Resource,
} from '../../lib/api/contracts'

const expensesPath = (profileId: string) =>
  `/profiles/${encodeURIComponent(profileId)}/operating-expenses`

const expensePath = (profileId: string, expenseId: string) =>
  `${expensesPath(profileId)}/${encodeURIComponent(expenseId)}`

export function listOperatingExpenses(
  profileId: string,
  month: string,
  category: OperatingExpenseCategory | null,
  page: number,
  signal?: AbortSignal,
): Promise<OperatingExpensesPage> {
  return apiRequest<OperatingExpensesPage>(expensesPath(profileId), {
    query: { month, page: String(page), category: category ?? undefined },
    signal,
  })
}

export async function createOperatingExpense(
  profileId: string,
  input: OperatingExpenseInput,
): Promise<OperatingExpense> {
  const response = await apiRequest<Resource<OperatingExpense>>(expensesPath(profileId), {
    method: 'POST',
    body: input,
  })
  return response.data
}

export async function updateOperatingExpense(
  profileId: string,
  expenseId: string,
  input: OperatingExpenseInput,
): Promise<OperatingExpense> {
  const response = await apiRequest<Resource<OperatingExpense>>(expensePath(profileId, expenseId), {
    method: 'PUT',
    body: input,
  })
  return response.data
}

export async function deleteOperatingExpense(profileId: string, expenseId: string): Promise<void> {
  await apiRequest<undefined>(expensePath(profileId, expenseId), { method: 'DELETE' })
}
