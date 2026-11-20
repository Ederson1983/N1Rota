import { apiRequest } from '../../lib/api/http'

export type SupportKind = 'bug' | 'question' | 'request' | 'contact'
export type TeamStatus = 'open' | 'in_progress' | 'waiting_customer' | 'resolved' | 'closed'

export interface SupportTicketSummary {
  id: string
  protocol: string
  kind: SupportKind
  subject: string
  status: 'open' | 'closed'
  team_status: TeamStatus
  created_at: string
  updated_at: string
}

/** Anexo de uma resposta da equipe: baixado do próprio N1Rota depois de buscado e validado. */
export interface SupportAttachment {
  id: string
  name: string
  content_type: string
  size: number
  status: 'available' | 'processing' | 'unavailable'
}

export interface SupportMessage {
  id: string
  author: 'customer' | 'team'
  author_name: string | null
  body: string
  created_at: string
  attachments?: SupportAttachment[]
}

export function attachmentUrl(ticketId: string, attachmentId: string): string {
  return `/api/v1/support/tickets/${encodeURIComponent(ticketId)}/attachments/${encodeURIComponent(attachmentId)}`
}

export interface SupportTicket extends SupportTicketSummary {
  contact_preference: { channel: string; value: string } | null
  messages: SupportMessage[]
}

export async function fetchTickets(signal?: AbortSignal): Promise<SupportTicketSummary[]> {
  return (await apiRequest<{ data: SupportTicketSummary[] }>('/support/tickets', { signal })).data
}

export async function fetchTicket(id: string, signal?: AbortSignal): Promise<SupportTicket> {
  return (await apiRequest<{ data: SupportTicket }>(`/support/tickets/${id}`, { signal })).data
}

export async function openTicket(body: {
  kind: 'bug' | 'question' | 'request'
  subject: string
  message: string
  origin_reference?: string
}): Promise<SupportTicket> {
  return (await apiRequest<{ data: SupportTicket }>('/support/tickets', { method: 'POST', body }))
    .data
}

export async function replyTicket(id: string, message: string): Promise<SupportTicket> {
  return (
    await apiRequest<{ data: SupportTicket }>(`/support/tickets/${id}/messages`, {
      method: 'POST',
      body: { message },
    })
  ).data
}

export async function closeTicket(id: string): Promise<SupportTicket> {
  return (
    await apiRequest<{ data: SupportTicket }>(`/support/tickets/${id}/close`, { method: 'POST' })
  ).data
}

export async function requestContact(body: {
  channel: 'email' | 'phone' | 'whatsapp'
  value: string
  subject: string
  message: string
}): Promise<SupportTicket> {
  return (
    await apiRequest<{ data: SupportTicket }>('/support/contact-requests', { method: 'POST', body })
  ).data
}
