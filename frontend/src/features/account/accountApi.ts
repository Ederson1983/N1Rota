import { apiRequest } from '../../lib/api/http'
import type { AccountInput, Resource, TenantContext } from '../../lib/api/contracts'

export async function updateAccount(input: AccountInput): Promise<TenantContext> {
  const response = await apiRequest<Resource<TenantContext>>('/account', {
    method: 'PUT',
    body: input,
  })
  return response.data
}
