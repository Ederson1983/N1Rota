import { createContext, useCallback, useContext } from 'react'
import { ApiError } from '../../lib/api/ApiError'
import type { AdminProfile } from './adminApi'

export type Status = 'loading' | 'guest' | 'authenticated'

export interface AdminSessionValue {
  status: Status
  admin: AdminProfile | null
  signIn(email: string, password: string): Promise<void>
  signOut(): Promise<void>
  /** Chamado quando uma resposta indica que a sessão do painel terminou. */
  expire(): void
}

export const AdminSessionContext = createContext<AdminSessionValue | null>(null)

export function useAdminSession(): AdminSessionValue {
  const value = useContext(AdminSessionContext)
  if (value === null)
    throw new Error('useAdminSession deve ser usado dentro de <AdminSessionProvider>.')
  return value
}

/** Encerra a sessão do painel quando o servidor responde 401. */
export function useAdminErrorHandler(): (error: unknown) => void {
  const { expire } = useAdminSession()
  return useCallback(
    (error: unknown) => {
      if (error instanceof ApiError && error.isUnauthenticated) expire()
    },
    [expire],
  )
}
