import type { ReactNode } from 'react'
import { Navigate, useLocation } from 'react-router'
import { Brand } from '../components/brand/Brand'
import { Alert } from '../components/ui/Alert'
import { Button } from '../components/ui/Button'
import { LoadingState } from '../components/ui/StatusViews'
import type { ProfileType } from '../lib/api/contracts'
import { VerifyEmailNotice } from '../features/auth/VerifyEmailNotice'
import { ProfileOnboarding } from '../features/profiles/ProfileOnboarding'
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

  if (session.status === 'unverified') {
    return <VerifyEmailNotice />
  }

  // Conta criada após a contratação: primeiro passo é escolher o perfil de veículo.
  if (session.status === 'authenticated' && session.profiles.length === 0) {
    return <ProfileOnboarding />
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

/** Login, cadastro e recuperação de senha: usuário autenticado é levado ao app. */
export function GuestOnly({ children }: { children: ReactNode }) {
  const session = useSession()
  const location = useLocation()

  if (session.status === 'loading') {
    return (
      <FullScreen>
        <LoadingState />
      </FullScreen>
    )
  }

  if (session.status === 'authenticated' || session.status === 'unverified') {
    return <Navigate to={returnPath(location.state)} replace />
  }

  return children
}

/**
 * Depois do login, volta para a contratação em andamento (quem já tinha
 * conta entra para contratar). Só caminhos internos do funil são aceitos.
 */
function returnPath(state: unknown): string {
  const from = (state as { from?: unknown } | null)?.from
  return typeof from === 'string' &&
    /^\/contratar(\/[A-Za-z0-9]{32})?(\?[A-Za-z0-9_=&%.\-/]*)?$/.test(from)
    ? from
    : '/'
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
