import { apiRequest } from '../../lib/api/http'
import type { DriverProfile, ProfileType, Resource } from '../../lib/api/contracts'

export async function createProfile(profileType: ProfileType): Promise<DriverProfile> {
  const response = await apiRequest<Resource<DriverProfile>>('/profiles', {
    method: 'POST',
    body: { profile_type: profileType },
  })
  return response.data
}
