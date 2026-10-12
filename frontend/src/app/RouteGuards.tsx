import type { ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router'
import { Brand } from '../components/brand/Brand'
import { Alert } from '../components/ui/Alert'
import { Button } from '../components/ui/Button'
import { LoadingState } from '../components/ui/StatusViews'
import type { ProfileType } from '../lib/api/contracts'
import { useSession } from '../features/session/SessionContext'
import styles from './RouteGuards.module.css'

/** Rotas autenticadas: exige sessão válida com tenant e perfil resolvidos. */
export function RequireSession({ children }: { children: ReactNode }) {
  const session = useSession()
  const location = useLocation()

  if (session.status === 'loading') {
    return (
      <FullScreen>
        <LoadingState label="Carregando sua conta…" />
      </FullScreen>
    )
  }

  if (session.status === 'guest') {
    return <Navigate to="/entrar" replace state={{ from: location.pathname }} />
  }

  if (session.status === 'unavailable' || session.activeProfile === null) {
    return (
      <FullScreen>
        <Alert
          tone="danger"
          title="Não foi possível abrir sua conta"
          action={
            <div className={styles.actions}>
              <Button variant="ghost" onClick={() => void session.reload()}>
                Tentar novamente
              </Button>
              {session.user && (
                <Button variant="subtle" onClick={() => void session.signOut()}>
                  Sair
                </Button>
              )}
            </div>
          }
        >
          {session.loadError?.message ?? 'Nenhum perfil de veículo ativo foi encontrado.'}
        </Alert>
      </FullScreen>
    )
  }

  return children
}

/** Login e cadastro: usuário autenticado é levado ao Dashboard. */
export function GuestOnly({ children }: { children: ReactNode }) {
  const session = useSession()

  if (session.status === 'loading') {
    return (
      <FullScreen>
        <LoadingState />
      </FullScreen>
    )
  }

  if (session.status === 'authenticated') {
    return <Navigate to="/" replace />
  }

  return children
}

function FullScreen({ children }: { children: ReactNode }) {
  return (
    <main className={styles.fullScreen}>
      <Brand size="lg" />
      <div className={styles.body}>{children}</div>
    </main>
  )
}

/** Módulos exclusivos de um tipo de perfil (aluguel: alugado; veículo/manutenção: próprio). */
export function OnlyForProfile({ type, children }: { type: ProfileType; children: ReactNode }) {
  const { activeProfile } = useSession()

  return activeProfile?.profile_type === type ? children : <Navigate to="/" replace />
}
