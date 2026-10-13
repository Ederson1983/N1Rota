import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react'
import { adminLogin, adminLogout, fetchAdminProfile, type AdminProfile } from './adminApi'
import { AdminSessionContext, type Status } from './AdminSessionContext'

/** Sessão do painel Nissitech (guard "admin"), independente da sessão do motorista. */
export function AdminSessionProvider({ children }: { children: ReactNode }) {
  const [status, setStatus] = useState<Status>('loading')
  const [admin, setAdmin] = useState<AdminProfile | null>(null)

  useEffect(() => {
    let active = true
    fetchAdminProfile().then(
      (profile) => {
        if (!active) return
        setAdmin(profile)
        setStatus('authenticated')
      },
      () => active && setStatus('guest'),
    )
    return () => {
      active = false
    }
  }, [])

  const signIn = useCallback(async (email: string, password: string) => {
    const profile = await adminLogin(email, password)
    setAdmin(profile)
    setStatus('authenticated')
  }, [])

  const signOut = useCallback(async () => {
    try {
      await adminLogout()
    } finally {
      setAdmin(null)
      setStatus('guest')
    }
  }, [])

  const expire = useCallback(() => {
    setAdmin(null)
    setStatus('guest')
  }, [])

  const value = useMemo(
    () => ({ status, admin, signIn, signOut, expire }),
    [status, admin, signIn, signOut, expire],
  )

  return <AdminSessionContext.Provider value={value}>{children}</AdminSessionContext.Provider>
}
