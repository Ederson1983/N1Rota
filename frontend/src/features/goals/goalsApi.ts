import { apiRequest } from '../../lib/api/http'
import type { GoalProgress, GoalTargets, Resource } from '../../lib/api/contracts'

const goalsPath = (profileId: string) => `/profiles/${encodeURIComponent(profileId)}/goals`

export async function fetchGoals(
  profileId: string,
  month: string,
  signal?: AbortSignal,
): Promise<GoalProgress> {
  const response = await apiRequest<Resource<GoalProgress>>(goalsPath(profileId), {
    query: { month },
    signal,
  })
  return response.data
}

export async function saveGoals(
  profileId: string,
  month: string,
  targets: GoalTargets,
): Promise<GoalProgress> {
  const response = await apiRequest<Resource<GoalProgress>>(goalsPath(profileId), {
    method: 'PUT',
    body: { month, ...targets },
  })
  return response.data
}
