import { apiRequest } from '../../lib/api/http'
import type {
  DailyTarget,
  FinancialSettings,
  FinancialSettingsInput,
  Resource,
} from '../../lib/api/contracts'

const profilePath = (profileId: string) => `/profiles/${encodeURIComponent(profileId)}`

export async function fetchDailyTarget(
  profileId: string,
  month: string,
  signal?: AbortSignal,
): Promise<DailyTarget> {
  const response = await apiRequest<Resource<DailyTarget>>(
    `${profilePath(profileId)}/daily-target`,
    {
      query: { month },
      signal,
    },
  )
  return response.data
}

export async function saveFinancialSettings(
  profileId: string,
  input: FinancialSettingsInput,
): Promise<FinancialSettings> {
  const response = await apiRequest<Resource<FinancialSettings>>(
    `${profilePath(profileId)}/financial-settings`,
    { method: 'PUT', body: input },
  )
  return response.data
}
