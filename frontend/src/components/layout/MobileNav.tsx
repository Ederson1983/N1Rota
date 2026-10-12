import { useState } from 'react'
import { Link, NavLink } from 'react-router'
import { useModalDialog } from '../../lib/hooks/useModalDialog'
import { Brand } from '../brand/Brand'
import { Icon } from '../icons/Icon'
import type { NavSection } from './navigation'
import { SideNav } from './SideNav'
import styles from './AppShell.module.css'

interface MobileNavProps {
  sections: NavSection[]
  footer: string
}

/**
 * Navegação inferior do celular: atalhos mais usados, ação "Registrar"
 * (ganho ou custo em dois toques) e menu completo de módulos.
 */
export function MobileNav({ sections, footer }: MobileNavProps) {
  const [menuOpen, setMenuOpen] = useState(false)
  const [registerOpen, setRegisterOpen] = useState(false)
  const menuRef = useModalDialog(menuOpen)
  const registerRef = useModalDialog(registerOpen)

  const tabClass = ({ isActive }: { isActive: boolean }) =>
    [styles.tab, isActive && styles.tabActive].filter(Boolean).join(' ')

  return (
    <>
      <nav className={styles.bottomNav} aria-label="Atalhos">
        <NavLink to="/" end className={tabClass}>
          <Icon name="dashboard" />
          <span>Início</span>
        </NavLink>
        <NavLink to="/ganhos" className={tabClass}>
          <Icon name="earnings" />
          <span>Ganhos</span>
        </NavLink>
        <button
          type="button"
          className={`${styles.tab} ${styles.tabPrimary}`}
          aria-haspopup="dialog"
          aria-expanded={registerOpen}
          onClick={() => setRegisterOpen(true)}
        >
          <span className={styles.tabPrimaryIcon}>
            <Icon name="plus" />
          </span>
          <span>Registrar</span>
        </button>
        <NavLink to="/regua" className={tabClass}>
          <Icon name="dailyTarget" />
          <span>Régua</span>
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
        ref={registerRef}
        className={styles.sheet}
        aria-labelledby="register-sheet-title"
        onClose={() => setRegisterOpen(false)}
      >
        <h2 id="register-sheet-title" className={styles.sheetTitle}>
          O que você quer registrar?
        </h2>
        <div className={styles.sheetOptions}>
          <Link
            to="/ganhos#registrar"
            className={styles.sheetOption}
            onClick={() => setRegisterOpen(false)}
          >
            <Icon name="earnings" size={22} />
            <span>
              <strong>Ganho</strong>
              <small>Corridas, gorjetas, km e horas</small>
            </span>
          </Link>
          <Link
            to="/custos#registrar"
            className={styles.sheetOption}
            onClick={() => setRegisterOpen(false)}
          >
            <Icon name="costs" size={22} />
            <span>
              <strong>Custo</strong>
              <small>Combustível, pedágio, lavagem…</small>
            </span>
          </Link>
        </div>
        <button type="button" className={styles.sheetCancel} onClick={() => setRegisterOpen(false)}>
          Cancelar
        </button>
      </dialog>

      <dialog
        ref={menuRef}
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
        <p className={styles.sidebarFooter}>{footer}</p>
      </dialog>
    </>
  )
}
