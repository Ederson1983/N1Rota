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

export interface LegalAcceptance {
  id: string
  type: string
  title: string
  version: number
  context: 'checkout' | 'signup' | 'in_app'
  accepted_at: string
  body_hash: string
}

export async function fetchLegalAcceptances(signal?: AbortSignal): Promise<LegalAcceptance[]> {
  return (await apiRequest<{ data: LegalAcceptance[] }>('/account/legal-acceptances', { signal }))
    .data
}

export async function downloadLegalReceipt(): Promise<void> {
  await apiDownload(
    '/account/legal-acceptances/receipt.pdf',
    {},
    'n1rota-comprovante-de-aceite.pdf',
  )
}
