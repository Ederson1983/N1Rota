import { ApiError } from './ApiError'

/**
 * Cliente HTTP da API N1Rota.
 *
 * Autenticação por sessão (cookie HttpOnly emitido pelo Laravel Sanctum).
 * Nenhum token é guardado em localStorage. Requisições que alteram estado
 * enviam o token CSRF lido do cookie XSRF-TOKEN.
 */
const API_PREFIX = '/api/v1'
const CSRF_COOKIE_URL = '/sanctum/csrf-cookie'
const CSRF_COOKIE_NAME = 'XSRF-TOKEN'
const CSRF_EXPIRED_STATUS = 419
const NO_CONTENT_STATUS = 204

const UNAUTHENTICATED_STATUS = 401

type HttpMethod = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'

type UnauthenticatedListener = (error: ApiError) => void

const unauthenticatedListeners = new Set<UnauthenticatedListener>()

/** Notifica a sessão quando o servidor indica que a autenticação expirou. */
export function onUnauthenticated(listener: UnauthenticatedListener): () => void {
  unauthenticatedListeners.add(listener)
  return () => unauthenticatedListeners.delete(listener)
}

export interface RequestOptions {
  method?: HttpMethod
  body?: unknown
  query?: Record<string, string | undefined>
  signal?: AbortSignal
  /** Requisição automática (não iniciada pela pessoa): não renova o prazo de inatividade. */
  passive?: boolean
}

export async function apiRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const method = options.method ?? 'GET'
  const changesState = method !== 'GET'

  if (changesState && readCookie(CSRF_COOKIE_NAME) === null) {
    await refreshCsrfCookie()
  }

  let response = await send(path, method, options)

  // Token CSRF expirado: renova uma única vez e repete.
  if (changesState && response.status === CSRF_EXPIRED_STATUS) {
    await refreshCsrfCookie()
    response = await send(path, method, options)
  }

  if (response.status === NO_CONTENT_STATUS) {
    return undefined as T
  }

  const payload: unknown = await response.json().catch(() => null)

  if (!response.ok) {
    const error = ApiError.fromResponse(response.status, payload)
    if (response.status === UNAUTHENTICATED_STATUS) {
      unauthenticatedListeners.forEach((listener) => listener(error))
    }
    throw error
  }

  return payload as T
}

async function send(path: string, method: HttpMethod, options: RequestOptions): Promise<Response> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  }

  const csrfToken = readCookie(CSRF_COOKIE_NAME)
  if (csrfToken !== null) {
    headers['X-XSRF-TOKEN'] = csrfToken
  }

  if (options.body !== undefined) {
    headers['Content-Type'] = 'application/json'
  }

  if (options.passive) {
    headers['X-N1Rota-Passive'] = '1'
  }

  try {
    return await fetch(buildUrl(path, options.query), {
      method,
      headers,
      credentials: 'same-origin',
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
      signal: options.signal,
    })
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      throw error
    }
    throw ApiError.network()
  }
}

async function refreshCsrfCookie(): Promise<void> {
  try {
    await fetch(CSRF_COOKIE_URL, {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
  } catch {
    throw ApiError.network()
  }
}

function buildUrl(path: string, query?: RequestOptions['query']): string {
  const url = API_PREFIX + path
  if (query === undefined) {
    return url
  }

  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined) {
      params.set(key, value)
    }
  }

  const search = params.toString()
  return search === '' ? url : `${url}?${search}`
}

function readCookie(name: string): string | null {
  const prefix = `${name}=`
  const entry = document.cookie.split('; ').find((cookie) => cookie.startsWith(prefix))

  return entry === undefined ? null : decodeURIComponent(entry.slice(prefix.length))
}

/** Baixa um arquivo da API (ex.: CSV) usando a sessão atual. */
export async function apiDownload(
  path: string,
  query: Record<string, string>,
  filename: string,
): Promise<void> {
  let response: Response
  try {
    response = await fetch(buildUrl(path, query), {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
    })
  } catch {
    throw ApiError.network()
  }

  if (!response.ok) {
    throw ApiError.fromResponse(response.status, await response.json().catch(() => null))
  }

  const url = URL.createObjectURL(await response.blob())
  const link = Object.assign(document.createElement('a'), { href: url, download: filename })
  // Safari e Firefox exigem o link no documento e cancelam o download se a
  // URL for revogada no mesmo ciclo do clique.
  link.style.display = 'none'
  document.body.append(link)
  link.click()
  link.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 60_000)
}
