import { apiDownload, apiRequest } from '../../lib/api/http'

interface MessageResponse {
  data: { message: string }
}

/** Baixa o arquivo JSON com todos os dados do titular. */
export async function exportMyData(): Promise<void> {
  const today = new Date().toISOString().slice(0, 10)
  await apiDownload('/account/export', {}, `n1rota-meus-dados-${today}.json`)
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
