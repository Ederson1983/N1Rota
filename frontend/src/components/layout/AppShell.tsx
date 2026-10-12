import { useEffect, useRef, useState } from 'react'
import { NavLink, Outlet, useLocation } from 'react-router'
import { ProfileSwitcher } from '../../features/profiles/ProfileSwitcher'
import { useAuthenticatedSession } from '../../features/session/SessionContext'
import { Brand } from '../brand/Brand'
import { Icon } from '../icons/Icon'
import { sectionsForProfile } from './navigation'
import { SideNav } from './SideNav'
import styles from './AppShell.module.css'

const APP_VERSION = '0.1.0'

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
        <p className={styles.sidebarFooter}>v{APP_VERSION} · Nissitech</p>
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

      <MobileNav sections={sections} />
    </div>
  )
}

function MobileNav({ sections }: { sections: ReturnType<typeof sectionsForProfile> }) {
  const [menuOpen, setMenuOpen] = useState(false)
  const dialogRef = useRef<HTMLDialogElement>(null)
  const location = useLocation()

  useEffect(() => {
    const dialog = dialogRef.current
    if (dialog === null) return
    if (menuOpen && !dialog.open) dialog.showModal()
    if (!menuOpen && dialog.open) dialog.close()
  }, [menuOpen])

  const tabClass = ({ isActive }: { isActive: boolean }) =>
    [styles.tab, isActive && styles.tabActive].filter(Boolean).join(' ')

  return (
    <>
      <nav className={styles.bottomNav} aria-label="Atalhos">
        <NavLink to="/" end className={tabClass}>
          <Icon name="dashboard" />
          <span>Início</span>
        </NavLink>
        <NavLink
          to="/ganhos"
          end
          className={({ isActive }) =>
            tabClass({ isActive: isActive && location.hash !== '#registrar' })
          }
        >
          <Icon name="earnings" />
          <span>Ganhos</span>
        </NavLink>
        <NavLink to="/ganhos#registrar" className={`${styles.tab} ${styles.tabPrimary}`}>
          <span className={styles.tabPrimaryIcon}>
            <Icon name="plus" />
          </span>
          <span>Registrar</span>
        </NavLink>
        <button
          type="button"
          className={styles.tab}
          aria-haspopup="dialog"
          aria-expanded={menuOpen}
          onClick={() => setMenuOpen(true)}
        >
          <Icon name="menu" />
          <span>Mais</span>
        </button>
      </nav>

      <dialog
        ref={dialogRef}
        className={styles.drawer}
        aria-label="Menu de módulos"
        onClose={() => setMenuOpen(false)}
      >
        <div className={styles.drawerHeader}>
          <Brand />
          <button
            type="button"
            className={styles.drawerClose}
            onClick={() => setMenuOpen(false)}
            aria-label="Fechar menu"
          >
            <Icon name="close" />
          </button>
        </div>
        <SideNav sections={sections} onNavigate={() => setMenuOpen(false)} />
        <p className={styles.sidebarFooter}>v{APP_VERSION} · Nissitech</p>
      </dialog>
    </>
  )
}
