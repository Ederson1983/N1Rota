import { apiRequest } from '../api/http'
import { onConsentChange, readConsent } from './consent'

/**
 * Camada central de eventos do funil, desacoplada das telas. As telas só
 * chamam track(); os adaptadores decidem se e como enviar.
 *
 * - Interno: sempre registra no próprio navegador (evento DOM, para testes).
 * - Meta Pixel e Google tag: só carregam com ID configurado no servidor E
 *   consentimento de publicidade. Sem isso, nenhum script externo é baixado.
 *
 * Eventos financeiros (Purchase) só são emitidos com o Event ID gerado pelo
 * servidor após a confirmação do provedor; o mesmo ID é usado pela
 * Conversions API, para a Meta deduplicar navegador e servidor.
 */
export type FunnelEventName = 'PageView' | 'ViewContent' | 'Lead' | 'InitiateCheckout' | 'Purchase'

export interface TrackOptions {
  eventId?: string | null
  value?: string | number | null
  currency?: string | null
}

export interface TrackedEvent extends TrackOptions {
  name: FunnelEventName
  sentTo: string[]
}

interface MarketingConfig {
  meta_pixel_id: string | null
  google_ads_id: string | null
  google_lead_label: string | null
  google_checkout_label: string | null
}

export const TRACK_EVENT = 'n1rota:track'

let configPromise: Promise<MarketingConfig | null> | null = null
let metaLoaded = false
let googleLoaded = false

type Fbq = ((...args: unknown[]) => void) & {
  queue?: unknown[]
  callMethod?: (...args: unknown[]) => void
}
type WindowWithTags = Window & {
  fbq?: Fbq
  _fbq?: Fbq
  dataLayer?: unknown[]
  gtag?: (...args: unknown[]) => void
}

function marketingConfig(): Promise<MarketingConfig | null> {
  configPromise ??= apiRequest<{ data: MarketingConfig }>('/marketing/config')
    .then((response) => response.data)
    .catch(() => null)
  return configPromise
}

function loadScript(src: string): void {
  const script = document.createElement('script')
  script.async = true
  script.src = src
  document.head.appendChild(script)
}

function ensureMeta(pixelId: string): void {
  if (metaLoaded) return
  metaLoaded = true
  const w = window as WindowWithTags
  if (!w.fbq) {
    const fbq: Fbq = (...args: unknown[]) => {
      if (fbq.callMethod) fbq.callMethod(...args)
      else fbq.queue?.push(args)
    }
    fbq.queue = []
    w.fbq = fbq
    w._fbq = fbq
    loadScript('https://connect.facebook.net/en_US/fbevents.js')
  }
  w.fbq?.('init', pixelId)
}

function ensureGoogle(adsId: string): void {
  if (googleLoaded) return
  googleLoaded = true
  const w = window as WindowWithTags
  w.dataLayer = w.dataLayer ?? []
  w.gtag = (...args: unknown[]) => {
    w.dataLayer?.push(args)
  }
  w.gtag('js', new Date())
  w.gtag('config', adsId)
  loadScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(adsId)}`)
}

export async function track(
  name: FunnelEventName,
  options: TrackOptions = {},
): Promise<TrackedEvent> {
  const sentTo: string[] = []
  const consent = readConsent()

  // URLs de retomada e ativação são capacidades secretas: tags externas podem
  // coletar a URL por conta própria. Conversões dessas páginas ficam no servidor.
  const privateJourney = /^\/(contratar\/|ativar(?:\/|$))/.test(window.location.pathname)
  if (consent?.advertising && !privateJourney) {
    const config = await marketingConfig()
    const w = window as WindowWithTags
    const value = options.value == null ? undefined : Number(options.value)

    if (config?.meta_pixel_id) {
      ensureMeta(config.meta_pixel_id)
      const custom = value === undefined ? {} : { value, currency: options.currency ?? 'BRL' }
      w.fbq?.('track', name, custom, options.eventId ? { eventID: options.eventId } : undefined)
      sentTo.push('meta')
    }

    if (config?.google_ads_id) {
      ensureGoogle(config.google_ads_id)
      const label =
        name === 'Lead'
          ? config.google_lead_label
          : name === 'InitiateCheckout'
            ? config.google_checkout_label
            : null
      if (label) {
        w.gtag?.('event', 'conversion', {
          send_to: `${config.google_ads_id}/${label}`,
          value,
          currency: options.currency ?? 'BRL',
          transaction_id: options.eventId ?? undefined,
        })
        sentTo.push('google')
      }
      // Compras do Google Ads são enviadas pelo servidor (pagamento confirmado), não daqui.
    }
  }

  const event: TrackedEvent = { name, ...options, sentTo }
  window.dispatchEvent(new CustomEvent<TrackedEvent>(TRACK_EVENT, { detail: event }))
  return event
}

/** Compra: no máximo uma vez por Event ID neste navegador (recarregar a página não repete). */
export function trackPurchaseOnce(eventId: string, value: string, currency: string): void {
  const key = `n1rota:purchase:${eventId}`
  try {
    if (window.sessionStorage.getItem(key) !== null) return
    window.sessionStorage.setItem(key, '1')
  } catch {
    // Sem armazenamento: a deduplicação por Event ID nas plataformas continua valendo.
  }
  void track('Purchase', { eventId, value, currency })
}

// Consentimento de publicidade dado depois: as tags passam a valer nos próximos eventos.
onConsentChange(() => {
  configPromise = null
})
