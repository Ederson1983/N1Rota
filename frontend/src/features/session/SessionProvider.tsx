import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { ApiError } from '../../lib/api/ApiError'
import { onUnauthenticated } from '../../lib/api/http'
import type { DriverProfile, ProfileType, TenantContext, User } from '../../lib/api/contracts'
import * as authApi from '../auth/authApi'
import { createProfile } from '../profiles/profilesApi'
import {
  forgetActiveProfile,
  pickActiveProfile,
  rememberActiveProfile,
} from './activeProfileStorage'
import { SessionContext, type SessionStatus, type SessionValue } from './SessionContext'

interface SessionState {
  status: SessionStatus
  user: User | null
  context: TenantContext | null
  activeProfileId: string | null
  loadError: ApiError | null
  notice: string | null
}

const GUEST_STATE: SessionState = {
  status: 'guest',
  user: null,
  context: null,
  activeProfileId: null,
  loadError: null,
  notice: null,
}

const LOADING_STATE: SessionState = { ...GUEST_STATE, status: 'loading' }

const EMAIL_NOT_VERIFIED = 'email_not_verified'
const SESSION_ENDED_NOTICE = 'Sua sessão terminou. Entre novamente para continuar.'
const SESSION_EXPIRED = 'session_expired'
/** Marcador entre abas do mesmo navegador (início/fim de sessão); não guarda credenciais. */
const AUTH_EVENT_KEY = 'n1rota:auth-event'

function broadcastAuthEvent(type: 'started' | 'ended'): void {
  try {
    localStorage.setItem(AUTH_EVENT_KEY, JSON.stringify({ type, at: Date.now() }))
  } catch {
    // Sem armazenamento: as outras abas descobrem na próxima requisição.
  }
}

/**
 * Estado de autenticação do SPA. O tenant e os perfis são sempre obtidos do
 * servidor (/tenant-context); o navegador nunca escolhe o tenant.
 */
export function SessionProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<SessionState>(LOADING_STATE)
  // Cada carga de sessão recebe uma geração; respostas de cargas anteriores
  // (ainda em voo após logout, recarga ou novo login) são descartadas.
  const generation = useRef(0)
  const nextGeneration = useCallback(() => ++generation.current, [])

  const loadAuthenticated = useCallback(async (user: User, loadGeneration: number) => {
    try {
      const context = await authApi.fetchTenantContext()
      if (loadGeneration !== generation.current) return
      setState({
        status: 'authenticated',
        user,
        context,
        activeProfileId: pickActiveProfile(context.profiles)?.id ?? null,
        loadError: null,
        notice: null,
      })
    } catch (error) {
      if (loadGeneration !== generation.current) return
      const apiError = toApiError(error)
      setState(
        apiError.code === EMAIL_NOT_VERIFIED
          ? { ...GUEST_STATE, status: 'unverified', user }
          : { ...GUEST_STATE, status: 'unavailable', user, loadError: apiError },
      )
    }
  }, [])

  const handleRestoreFailure = useCallback((error: unknown, loadGeneration: number) => {
    if (loadGeneration !== generation.current) return
    const apiError = toApiError(error)
    setState(
      apiError.isUnauthenticated
        ? {
            ...GUEST_STATE,
            // Expiração por inatividade descoberta numa recarga: avisa o motivo.
            notice: apiError.code === SESSION_EXPIRED ? apiError.message : null,
          }
        : { ...GUEST_STATE, status: 'unavailable', loadError: apiError },
    )
  }, [])

  /** Restaura a sessão a partir do cookie existente. */
  const restore = useCallback(
    (options: { passive?: boolean } = {}) => {
      const loadGeneration = nextGeneration()
      return authApi.fetchCurrentUser(options).then(
        (user) => loadAuthenticated(user, loadGeneration),
        (error: unknown) => handleRestoreFailure(error, loadGeneration),
      )
    },
    [loadAuthenticated, handleRestoreFailure, nextGeneration],
  )

  const reload = useCallback(async () => {
    setState(LOADING_STATE)
    await restore()
  }, [restore])

  useEffect(() => {
    void restore()
  }, [restore])

  // Sessão encerrada pelo servidor (expirada, senha redefinida, conta suspensa).
  // Sem sessão aberta, um 401 só confirma o estado de visitante (ex.: /me de
  // uma carga anterior) e não pode invalidar um login ou cadastro em curso.
  const hasOpenSession = useRef(false)
  useEffect(() => {
    hasOpenSession.current = state.status === 'authenticated' || state.status === 'unverified'
  }, [state.status])

  useEffect(
    () =>
      onUnauthenticated((error) => {
        if (!hasOpenSession.current) return
        hasOpenSession.current = false
        generation.current += 1
        broadcastAuthEvent('ended')
        setState({
          ...GUEST_STATE,
          notice: error.code === SESSION_EXPIRED ? error.message : SESSION_ENDED_NOTICE,
        })
      }),
    [],
  )

  // Outras abas: saída ou expiração encerram aqui também (sem chamar a API);
  // um login em outra aba é conferido por uma consulta automática.
  useEffect(() => {
    function onStorage(event: StorageEvent) {
      if (event.key !== AUTH_EVENT_KEY || event.newValue === null) return
      const { type } = JSON.parse(event.newValue) as { type: 'started' | 'ended' }
      if (type === 'ended' && hasOpenSession.current) {
        hasOpenSession.current = false
        generation.current += 1
        forgetActiveProfile()
        setState({ ...GUEST_STATE, notice: SESSION_ENDED_NOTICE })
      } else if (type === 'started' && !hasOpenSession.current) {
        void restore({ passive: true })
      }
    }
    window.addEventListener('storage', onStorage)
    return () => window.removeEventListener('storage', onStorage)
  }, [restore])

  const signIn = useCallback(
    async (input: authApi.LoginInput) => {
      const loadGeneration = nextGeneration()
      const user = await authApi.login(input)
      broadcastAuthEvent('started')
      await loadAuthenticated(user, loadGeneration)
    },
    [loadAuthenticated, nextGeneration],
  )

  const signUp = useCallback(
    async (input: authApi.RegisterInput) => {
      const loadGeneration = nextGeneration()
      const user = await authApi.register(input)
      broadcastAuthEvent('started')
      await loadAuthenticated(user, loadGeneration)
    },
    [loadAuthenticated, nextGeneration],
  )

  const signOut = useCallback(async () => {
    // Cargas em voo não podem reautenticar a tela depois do logout.
    nextGeneration()
    try {
      await authApi.logout()
    } finally {
      forgetActiveProfile()
      broadcastAuthEvent('ended')
      setState(GUEST_STATE)
    }
  }, [nextGeneration])

  const selectProfile = useCallback((profileId: string) => {
    rememberActiveProfile(profileId)
    setState((current) => ({ ...current, activeProfileId: profileId }))
  }, [])

  const addProfile = useCallback(async (profileType: ProfileType) => {
    const profile = await createProfile(profileType)
    rememberActiveProfile(profile.id)
    setState((current) =>
      current.context === null
        ? current
        : {
            ...current,
            context: { ...current.context, profiles: [...current.context.profiles, profile] },
            activeProfileId: profile.id,
          },
    )
  }, [])

  const applyAccount = useCallback((context: TenantContext, userName: string) => {
    setState((current) =>
      current.user === null
        ? current
        : { ...current, context, user: { ...current.user, name: userName } },
    )
  }, [])

  const value = useMemo<SessionValue>(() => {
    const profiles: DriverProfile[] = state.context?.profiles ?? []

    return {
      status: state.status,
      user: state.user,
      tenant: state.context?.tenant ?? null,
      profiles,
      activeProfile: profiles.find((profile) => profile.id === state.activeProfileId) ?? null,
      loadError: state.loadError,
      notice: state.notice,
      signIn,
      signUp,
      signOut,
      selectProfile,
      addProfile,
      applyAccount,
      reload,
    }
  }, [state, signIn, signUp, signOut, selectProfile, addProfile, applyAccount, reload])

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}

function toApiError(error: unknown): ApiError {
  if (error instanceof ApiError) {
    return error
  }
  console.error(error)
  return ApiError.network()
}
