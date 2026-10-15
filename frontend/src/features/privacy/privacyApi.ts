import { apiDownload, apiRequest } from '../../lib/api/http'

interface MessageResponse {
  data: { message: string }
}

export interface PrivacyState {
  deletion: { status: 'pending_confirmation'; requested_at: string; expires_at: string } | null
  last_copy_at: string | null
  open_subscription: boolean
}

export async function fetchPrivacyState(signal?: AbortSignal): Promise<PrivacyState> {
  const response = await apiRequest<{ data: PrivacyState }>('/account/privacy', { signal })
  return response.data
}

/** Documento PDF legível com todos os dados do titular. */
export async function downloadDataCopy(): Promise<void> {
  const today = new Date().toISOString().slice(0, 10)
  await apiDownload('/account/data-copy.pdf', {}, `n1rota-copia-dos-meus-dados-${today}.pdf`)
}

export async function requestAccountDeletion(password: string): Promise<string> {
  const response = await apiRequest<MessageResponse>('/account/deletion-request', {
    method: 'POST',
    body: { password },
  })
  return response.data.message
}

export async function confirmAccountDeletion(token: string): Promise<string> {
  const response = await apiRequest<MessageResponse>('/auth/account-deletion/confirm', {
    method: 'POST',
    body: { token },
  })
  return response.data.message
}
