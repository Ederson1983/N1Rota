/**
 * Canais oficiais de atendimento da NISSITECH. O e-mail é de contato (não é
 * o remetente dos e-mails do sistema).
 */
export const SUPPORT_EMAIL = 'nissilab.tech@gmail.com'

export const SUPPORT_WHATSAPP_URL = 'https://wa.me/5551999161286'

export function supportMailto(subject: string): string {
  return `mailto:${SUPPORT_EMAIL}?subject=${encodeURIComponent(subject)}`
}
