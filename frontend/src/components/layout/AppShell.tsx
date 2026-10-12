import { Outlet } from 'react-router'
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
  const { activeProfile } = useAuthenticatedSession()
  const sections = sectionsForProfile(activeProfile.profile_type)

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
        <p className={styles.sidebarFooter}>{FOOTER}</p>
      </aside>

      <header className={styles.topbar}>
        <Brand />
        <div className={styles.topbarProfile}>
          <ProfileSwitcher align="end" />
        </div>
      </header>

      <main id="conteudo" className={styles.main} tabIndex={-1}>
        <Outlet />
      </main>

      <MobileNav sections={sections} footer={FOOTER} />
    </div>
  )
}
