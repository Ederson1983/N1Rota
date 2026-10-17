import { Link, Outlet } from 'react-router'
import { EvaluationProvider, useEvaluation } from '../../features/evaluation/EvaluationContext'
import evaluationStyles from '../../features/evaluation/Evaluation.module.css'
import { ProfileSwitcher } from '../../features/profiles/ProfileSwitcher'
import { useAuthenticatedSession } from '../../features/session/SessionContext'
import { Brand } from '../brand/Brand'
import { MobileNav } from './MobileNav'
import { sectionsForProfile } from './navigation'
import { SideNav } from './SideNav'
import styles from './AppShell.module.css'

const APP_VERSION = '0.2.0'
const FOOTER = `v${APP_VERSION} · Nissitech`

/**
 * Layout autenticado.
 * - Desktop (≥ 1024 px): sidebar fixa, como no Rota Livre.
 * - Celular: barra superior, navegação inferior com as ações mais usadas e
 *   menu completo em gaveta.
 */
export function AppShell() {
  return (
    <EvaluationProvider>
      <ShellLayout />
    </EvaluationProvider>
  )
}

function formatShort(iso: string): string {
  return new Date(iso).toLocaleDateString('pt-BR', { timeZone: 'America/Sao_Paulo' })
}

function ShellLayout() {
  const { activeProfile } = useAuthenticatedSession()
  const evaluation = useEvaluation()?.data ?? null
  const grant = evaluation?.grant ?? null
  const sections = sectionsForProfile(activeProfile.profile_type, { evaluation: grant !== null })
  // Indicação discreta do acesso de avaliação (sem banners nem interrupções).
  const evaluationNote =
    grant?.status === 'active'
      ? `Avaliação: ${grant.days_remaining} ${grant.days_remaining === 1 ? 'dia' : 'dias'} · até ${formatShort(grant.ends_at)}`
      : grant && evaluation?.can_submit
        ? 'Avaliação encerrada · envie sua avaliação final'
        : null

  return (
    <div className={styles.shell}>
      <a className={styles.skipLink} href="#conteudo">
        Pular para o conteúdo
      </a>

      <aside className={styles.sidebar}>
        <div className={styles.sidebarBrand}>
          <Brand />
        </div>
        <div className={styles.sidebarProfile}>
          <ProfileSwitcher />
        </div>
        <div className={styles.sidebarNav}>
          <SideNav sections={sections} />
        </div>
        {evaluationNote && (
          <Link to="/avaliar" className={evaluationStyles.badge}>
            <strong>Programa de Avaliação</strong>
            <br />
            {evaluationNote}
          </Link>
        )}
        <p className={styles.sidebarFooter}>{FOOTER}</p>
      </aside>

      <header className={styles.topbar}>
        <Brand />
        <div className={styles.topbarProfile}>
          <ProfileSwitcher align="end" showSignOut={false} />
        </div>
      </header>

      <main id="conteudo" className={styles.main} tabIndex={-1}>
        <Outlet />
      </main>

      <MobileNav
        sections={sections}
        footer={evaluationNote ? `${evaluationNote} · ${FOOTER}` : FOOTER}
      />
    </div>
  )
}
