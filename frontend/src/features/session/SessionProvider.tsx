import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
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

/**
 * Estado de autenticação do SPA. O tenant e os perfis são sempre obtidos do
 * servidor (/tenant-context); o navegador nunca escolhe o tenant.
 */
export function SessionProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<SessionState>(LOADING_STATE)

  const loadAuthenticated = useCallback(async (user: User) => {
    try {
      const context = await authApi.fetchTenantContext()
      setState({
        status: 'authenticated',
        user,
        context,
        activeProfileId: pickActiveProfile(context.profiles)?.id ?? null,
        loadError: null,
        notice: null,
      })
    } catch (error) {
      const apiError = toApiError(error)
      setState(
        apiError.code === EMAIL_NOT_VERIFIED
          ? { ...GUEST_STATE, status: 'unverified', user }
          : { ...GUEST_STATE, status: 'unavailable', user, loadError: apiError },
      )
    }
  }, [])

  const handleRestoreFailure = useCallback((error: unknown) => {
    const apiError = toApiError(error)
    setState(
      apiError.isUnauthenticated
        ? GUEST_STATE
        : { ...GUEST_STATE, status: 'unavailable', loadError: apiError },
    )
  }, [])

  /** Restaura a sessão a partir do cookie existente. */
  const restore = useCallback(
    () => authApi.fetchCurrentUser().then(loadAuthenticated, handleRestoreFailure),
    [loadAuthenticated, handleRestoreFailure],
  )

  const reload = useCallback(async () => {
    setState(LOADING_STATE)
    await restore()
  }, [restore])

  useEffect(() => {
    void authApi.fetchCurrentUser().then(loadAuthenticated, handleRestoreFailure)
  }, [loadAuthenticated, handleRestoreFailure])

  // Sessão encerrada pelo servidor (expirada, senha redefinida, conta suspensa).
  useEffect(
    () =>
      onUnauthenticated(() =>
        setState((current) =>
          current.status === 'authenticated' || current.status === 'unverified'
            ? { ...GUEST_STATE, notice: SESSION_ENDED_NOTICE }
            : GUEST_STATE,
        ),
      ),
    [],
  )

  const signIn = useCallback(
    async (input: authApi.LoginInput) => {
      const user = await authApi.login(input)
      await loadAuthenticated(user)
    },
    [loadAuthenticated],
  )

  const signUp = useCallback(
    async (input: authApi.RegisterInput) => {
      const user = await authApi.register(input)
      await loadAuthenticated(user)
    },
    [loadAuthenticated],
  )

  const signOut = useCallback(async () => {
    try {
      await authApi.logout()
    } finally {
      forgetActiveProfile()
      setState(GUEST_STATE)
    }
  }, [])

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
