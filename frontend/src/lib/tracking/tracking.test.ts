import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { attributionFromUrl, campaignQuery, signupAttributionFromUrl } from './attribution'
import { readConsent, saveConsent } from './consent'
import { TRACK_EVENT, track, trackPurchaseOnce, type TrackedEvent } from './tracker'

function captureEvents(): TrackedEvent[] {
  const events: TrackedEvent[] = []
  window.addEventListener(TRACK_EVENT, (event) =>
    events.push((event as CustomEvent<TrackedEvent>).detail),
  )
  return events
}

const CONFIG = {
  data: {
    meta_pixel_id: '1234567890',
    google_ads_id: 'AW-123',
    google_lead_label: 'lead-label',
    google_checkout_label: null,
  },
}

describe('camada de eventos do funil', () => {
  beforeEach(() => {
    window.localStorage.clear()
    window.sessionStorage.clear()
    document.head.querySelectorAll('script').forEach((script) => script.remove())
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response(JSON.stringify(CONFIG), { status: 200 })),
    )
  })

  afterEach(() => {
    window.history.replaceState(null, '', '/')
    vi.unstubAllGlobals()
    delete (window as { fbq?: unknown }).fbq
  })

  it('links secretos de contratação e ativação não carregam tags nem enviam a URL', async () => {
    saveConsent({ analytics: true, advertising: true })
    for (const path of ['/contratar/SecretResumeId', '/ativar?token=secret']) {
      window.history.replaceState(null, '', path)
      const event = await track('Purchase', { eventId: 'confirmed-local', value: '29.90' })
      expect(event.sentTo).toEqual([])
    }
    expect(fetch).not.toHaveBeenCalled()
    expect(document.head.querySelector('script[src*="facebook"]')).toBeNull()
  })

  it('sem escolha de consentimento, nada além do registro interno acontece', async () => {
    expect(readConsent()).toBeNull()

    const event = await track('Lead', { eventId: 'evt-1' })

    expect(event.sentTo).toEqual([])
    expect(fetch).not.toHaveBeenCalled()
    expect(document.head.querySelector('script[src*="facebook"]')).toBeNull()
    expect(document.head.querySelector('script[src*="googletagmanager"]')).toBeNull()
  })

  it('recusa de publicidade mantém as tags desligadas mesmo com IDs configurados', async () => {
    saveConsent({ analytics: true, advertising: false })

    const event = await track('InitiateCheckout', { eventId: 'evt-2', value: '29.90' })

    expect(event.sentTo).toEqual([])
    expect(document.head.querySelector('script[src*="facebook"]')).toBeNull()
  })

  it('com consentimento de publicidade, Pixel recebe o mesmo Event ID do servidor', async () => {
    saveConsent({ analytics: true, advertising: true })

    const event = await track('Lead', { eventId: 'evt-3' })

    expect(event.sentTo).toEqual(['meta', 'google'])
    expect(document.head.querySelector('script[src*="connect.facebook.net"]')).not.toBeNull()
    const queue = (window as { fbq?: { queue?: unknown[][] } }).fbq?.queue ?? []
    expect(queue).toContainEqual(['track', 'Lead', {}, { eventID: 'evt-3' }])
  })

  it('compra é emitida uma única vez por Event ID, mesmo recarregando a página', async () => {
    const events = captureEvents()

    trackPurchaseOnce('compra-1', '29.90', 'BRL')
    trackPurchaseOnce('compra-1', '29.90', 'BRL')
    await vi.waitFor(() =>
      expect(events.filter((event) => event.name === 'Purchase')).toHaveLength(1),
    )

    expect(events.find((event) => event.name === 'Purchase')).toMatchObject({
      eventId: 'compra-1',
      value: '29.90',
    })
  })
})

describe('atribuição de campanha', () => {
  it('lê apenas UTMs e identificadores de clique conhecidos e a página de origem', () => {
    const result = attributionFromUrl(
      '?utm_source=instagram&utm_campaign=lancamento&fbclid=abc&email=ana@x.com&lp=/produtos/n1rota/&lp2=x',
      'https://nissitec.com.br/produtos/n1rota/',
    )

    expect(result).toEqual({
      utm_source: 'instagram',
      utm_campaign: 'lancamento',
      fbclid: 'abc',
      landing_path: '/produtos/n1rota/',
      referrer_host: 'nissitec.com.br',
    })
  })

  it('descarta valores longos demais e caminhos de origem inválidos', () => {
    const result = attributionFromUrl(`?utm_term=${'x'.repeat(300)}&lp=https://outro.site/`, '')

    expect(result).toEqual({})
  })

  it('preserva a campanha ao navegar entre etapas do funil', () => {
    expect(campaignQuery('?utm_source=meta&plano=teste&token=segredo')).toBe(
      '?utm_source=meta&plano=teste',
    )
    expect(campaignQuery('')).toBe('')
  })
})

describe('origem do cadastro gratuito', () => {
  it('leva só UTMs e a página de origem; nunca identificadores de clique ou referrer', () => {
    expect(
      signupAttributionFromUrl(
        '?utm_source=instagram&utm_medium=reels&utm_campaign=lancamento&gclid=abc&fbclid=def&lp=/produtos/n1rota/&email=x@y.com',
      ),
    ).toEqual({
      utm_source: 'instagram',
      utm_medium: 'reels',
      utm_campaign: 'lancamento',
      landing_path: '/produtos/n1rota/',
    })
  })

  it('sem UTMs devolve objeto vazio (o cadastro segue normalmente)', () => {
    expect(signupAttributionFromUrl('')).toEqual({})
  })
})
