/**
 * Atribuição de campanha lida da URL de chegada ao funil (/contratar). A
 * página de vendas repassa UTMs e identificadores de clique nos links; nada
 * fica guardado em cookie. O servidor saneia de novo e descarta
 * identificadores de clique sem consentimento de publicidade.
 */
const KEYS = [
  'utm_source',
  'utm_medium',
  'utm_campaign',
  'utm_content',
  'utm_term',
  'gclid',
  'gbraid',
  'wbraid',
  'fbclid',
] as const
const MAX_LENGTH = 255

export type Attribution = Partial<
  Record<(typeof KEYS)[number] | 'landing_path' | 'referrer_host', string>
>

export function attributionFromUrl(search: string, referrer = document.referrer): Attribution {
  const params = new URLSearchParams(search)
  const result: Attribution = {}

  for (const key of KEYS) {
    const value = params.get(key)?.trim()
    if (value && value.length <= MAX_LENGTH) result[key] = value
  }

  // Página de vendas de origem (repassada pelos botões como "lp").
  const landing = params.get('lp')
  if (landing && /^\/[A-Za-z0-9/_\-.]{0,199}$/.test(landing)) result.landing_path = landing

  try {
    if (referrer) result.referrer_host = new URL(referrer).hostname
  } catch {
    // Referrer inválido: ignorado.
  }

  return result
}

const SIGNUP_KEYS = [
  'utm_source',
  'utm_medium',
  'utm_campaign',
  'utm_content',
  'utm_term',
  'landing_path',
] as const

/** Origem de campanha do cadastro gratuito: só UTMs e página de origem. */
export type SignupAttribution = Partial<Record<(typeof SIGNUP_KEYS)[number], string>>

/**
 * UTMs da URL de chegada ao cadastro (o site só as repassa com consentimento de
 * medição). Sem identificadores de clique nem referrer; nada é guardado no
 * navegador. O servidor saneia de novo e grava só um evento agregado.
 */
export function signupAttributionFromUrl(search: string): SignupAttribution {
  const all = attributionFromUrl(search, '')
  const campaign: SignupAttribution = {}
  for (const key of SIGNUP_KEYS) {
    const value = all[key]
    if (value !== undefined) campaign[key] = value
  }
  return campaign
}

/** Mantém as UTMs nos links internos do funil (troca de página sem perder a origem). */
export function campaignQuery(search: string): string {
  const params = new URLSearchParams(search)
  const kept = new URLSearchParams()
  for (const key of [...KEYS, 'lp', 'plano']) {
    const value = params.get(key)
    if (value) kept.set(key, value)
  }
  const query = kept.toString()
  return query === '' ? '' : `?${query}`
}
