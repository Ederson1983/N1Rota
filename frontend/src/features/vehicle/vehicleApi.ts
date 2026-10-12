import { apiRequest } from '../../lib/api/http'
import type {
  MaintenanceInput,
  MaintenanceOverview,
  VehicleInput,
  VehicleOverview,
} from '../../lib/api/contracts'
import { profileUrl } from '../profileUrl'

export async function fetchVehicle(profileId: string, signal?: AbortSignal) {
  return (await apiRequest<{ data: VehicleOverview }>(profileUrl(profileId, 'vehicle'), { signal }))
    .data
}

export async function saveVehicle(profileId: string, input: VehicleInput) {
  const response = await apiRequest<{ data: VehicleOverview }>(profileUrl(profileId, 'vehicle'), {
    method: 'PUT',
    body: input,
  })
  return response.data
}

export async function fetchMaintenance(profileId: string, signal?: AbortSignal) {
  const response = await apiRequest<{ data: MaintenanceOverview }>(
    profileUrl(profileId, 'maintenance-records'),
    { signal },
  )
  return response.data
}

export async function saveMaintenance(profileId: string, input: MaintenanceInput, id?: string) {
  await apiRequest(
    profileUrl(profileId, id ? `maintenance-records/${id}` : 'maintenance-records'),
    {
      method: id ? 'PUT' : 'POST',
      body: input,
    },
  )
}

export async function deleteMaintenance(profileId: string, id: string) {
  await apiRequest<undefined>(profileUrl(profileId, `maintenance-records/${id}`), {
    method: 'DELETE',
  })
}
