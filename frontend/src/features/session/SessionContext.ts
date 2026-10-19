import { createContext, useContext } from 'react'
import type { ApiError } from '../../lib/api/ApiError'
import type { DriverProfile, ProfileType, TenantContext, User } from '../../lib/api/contracts'
import type { LoginInput, RegisterInput, PendingRegistration } from '../auth/authApi'

/** unverified: autenticado, mas o e-mail ainda não foi confirmado (sem acesso aos dados). */
export type SessionStatus = 'loading' | 'guest' | 'authenticated' | 'unverified' | 'unavailable'

export interface SessionValue {
  status: SessionStatus
  user: User | null
  tenant: TenantContext['tenant'] | null
  profiles: DriverProfile[]
  activeProfile: DriverProfile | null
  /** Falha ao carregar a sessão (sem conexão, conta sem vínculo ativo...). */
  loadError: ApiError | null
  /** Aviso para a tela de login (sessão encerrada pelo servidor). */
  notice: string | null
  signIn(input: LoginInput): Promise<void>
  signUp(input: RegisterInput): Promise<PendingRegistration>
  signOut(): Promise<void>
  selectProfile(profileId: string): void
  addProfile(profileType: ProfileType): Promise<void>
  /** Aplica dados do motorista atualizados no servidor (PUT /account). */
  applyAccount(context: TenantContext, user: Pick<User, 'name' | 'phone'>): void
  reload(): Promise<void>
}

export const SessionContext = createContext<SessionValue | null>(null)

export function useSession(): SessionValue {
  const session = useContext(SessionContext)

  if (session === null) {
    throw new Error('useSession deve ser usado dentro de <SessionProvider>.')
  }

  return session
}

/** Atalho para telas que exigem sessão autenticada com perfil resolvido. */
export function useAuthenticatedSession(): SessionValue & {
  user: User
  tenant: TenantContext['tenant']
  activeProfile: DriverProfile
} {
  const session = useSession()

  if (session.user === null || session.tenant === null || session.activeProfile === null) {
    throw new Error('Sessão autenticada indisponível.')
  }

  return session as ReturnType<typeof useAuthenticatedSession>
}
