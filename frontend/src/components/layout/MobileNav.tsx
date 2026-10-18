import { useState } from 'react'
import { useSession } from '../../features/session/SessionContext'
import { Link, NavLink } from 'react-router'
import { useHistoryOverlay } from '../../lib/hooks/useHistoryOverlay'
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
 * (ganho ou custo em dois toques) e menu completo de módulos em gaveta à
 * esquerda (mesmo lado da sidebar do desktop). O "voltar" do aparelho fecha
 * a gaveta/folha; tocar fora também fecha.
 */
export function MobileNav({ sections, footer }: MobileNavProps) {
  const { signOut } = useSession()
  const [menuOpen, setMenuOpen] = useState(false)
  const [registerOpen, setRegisterOpen] = useState(false)
  const closeMenu = useHistoryOverlay(menuOpen, () => setMenuOpen(false))
  const closeRegister = useHistoryOverlay(registerOpen, () => setRegisterOpen(false))
  // Toque no fundo fecha (o Esc vem do próprio <dialog>).
  const menuRef = useModalDialog(menuOpen, closeMenu)
  const registerRef = useModalDialog(registerOpen, closeRegister)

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
          <span>Meta do Dia</span>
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
        onCancel={(event) => {
          event.preventDefault()
          closeRegister()
        }}
        onClose={() => closeRegister()}
      >
        <h2 id="register-sheet-title" className={styles.sheetTitle}>
          O que você quer registrar?
        </h2>
        <div className={styles.sheetOptions}>
          <Link
            to="/ganhos#registrar"
            replace
            className={styles.sheetOption}
            onClick={() => closeRegister({ navigated: true })}
          >
            <Icon name="earnings" size={22} />
            <span>
              <strong>Ganho</strong>
              <small>Corridas, gorjetas, km e horas</small>
            </span>
          </Link>
          <Link
            to="/custos#registrar"
            replace
            className={styles.sheetOption}
            onClick={() => closeRegister({ navigated: true })}
          >
            <Icon name="costs" size={22} />
            <span>
              <strong>Custo</strong>
              <small>Combustível, pedágio, lavagem…</small>
            </span>
          </Link>
        </div>
        <button type="button" className={styles.sheetCancel} onClick={() => closeRegister()}>
          Cancelar
        </button>
      </dialog>

      <dialog
        ref={menuRef}
        className={styles.drawer}
        aria-label="Menu de módulos"
        onCancel={(event) => {
          event.preventDefault()
          closeMenu()
        }}
        onClose={() => closeMenu()}
      >
        <div className={styles.drawerHeader}>
          <Brand />
          <button
            type="button"
            className={styles.drawerClose}
            onClick={() => closeMenu()}
            aria-label="Fechar menu"
          >
            <Icon name="close" />
          </button>
        </div>
        <SideNav sections={sections} replace onNavigate={() => closeMenu({ navigated: true })} />
        <button
          type="button"
          className={styles.drawerSignOut}
          onClick={() => {
            closeMenu()
            void signOut()
          }}
        >
          <Icon name="logout" />
          <span>Sair</span>
        </button>
        <p className={styles.sidebarFooter}>{footer}</p>
      </dialog>
    </>
  )
}
