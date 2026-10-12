import { apiRequest } from '../../lib/api/http'
import type {
  RentalOverview,
  RentalPaymentInput,
  RentalSettingsInput,
} from '../../lib/api/contracts'
import { profileUrl } from '../profileUrl'

export async function fetchRental(profileId: string, month: string, signal?: AbortSignal) {
  const response = await apiRequest<{ data: RentalOverview }>(profileUrl(profileId, 'rental'), {
    query: { month },
    signal,
  })
  return response.data
}

export async function saveRentalSettings(profileId: string, input: RentalSettingsInput) {
  await apiRequest(profileUrl(profileId, 'rental/settings'), { method: 'PUT', body: input })
}

export async function createRentalPayment(profileId: string, input: RentalPaymentInput) {
  await apiRequest(profileUrl(profileId, 'rental/payments'), { method: 'POST', body: input })
}

export async function deleteRentalPayment(profileId: string, id: string) {
  await apiRequest<undefined>(profileUrl(profileId, `rental/payments/${id}`), { method: 'DELETE' })
}
