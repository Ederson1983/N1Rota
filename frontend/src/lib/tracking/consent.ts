/**
 * Preferências de cookies e mensuração do visitante (somente neste navegador).
 *
 * - Necessários: sempre ativos (sessão, segurança, preferências).
 * - Medição: contagem de visitas sem identificação pessoal.
 * - Publicidade: Meta Pixel e Google tag (remarketing e conversões).
 *
 * Sem escolha registrada, nada além do necessário é ativado.
 */
export interface ConsentChoice {
  analytics: boolean
  advertising: boolean
  decidedAt: string
  version: number
}

export const CONSENT_VERSION = 1
const STORAGE_KEY = 'n1rota:consent:v1'

type Listener = (choice: ConsentChoice | null) => void
const listeners = new Set<Listener>()

export function readConsent(): ConsentChoice | null {
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY)
    if (raw === null) return null
    const parsed = JSON.parse(raw) as Partial<ConsentChoice>
    if (parsed.version !== CONSENT_VERSION) return null
    return {
      analytics: parsed.analytics === true,
      advertising: parsed.advertising === true,
      decidedAt: String(parsed.decidedAt ?? ''),
      version: CONSENT_VERSION,
    }
  } catch {
    return null
  }
}

export function saveConsent(
  choice: Pick<ConsentChoice, 'analytics' | 'advertising'>,
): ConsentChoice {
  const stored: ConsentChoice = {
    analytics: choice.analytics,
    advertising: choice.advertising,
    decidedAt: new Date().toISOString(),
    version: CONSENT_VERSION,
  }
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(stored))
  } catch {
    // Navegação privada sem armazenamento: vale só nesta página.
  }
  listeners.forEach((listener) => listener(stored))
  return stored
}

export function onConsentChange(listener: Listener): () => void {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

/** Consentimento enviado ao servidor junto com a identificação. */
export function consentForServer(): { analytics: boolean; advertising: boolean } {
  const choice = readConsent()
  return { analytics: choice?.analytics ?? false, advertising: choice?.advertising ?? false }
}
