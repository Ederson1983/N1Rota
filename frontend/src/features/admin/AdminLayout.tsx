import { NavLink, Outlet } from 'react-router'
import { Brand } from '../../components/brand/Brand'
import { Button } from '../../components/ui/Button'
import { LoadingState } from '../../components/ui/StatusViews'
import { AdminLoginPage } from './AdminLoginPage'
import { useAdminSession } from './AdminSessionContext'
import { NissitechSymbol } from './NissitechBrand'
import styles from './AdminLayout.module.css'

const LINKS = [
  { to: '/admin', label: 'Visão geral', end: true },
  { to: '/admin/clientes', label: 'Clientes' },
  { to: '/admin/assinaturas', label: 'Assinaturas' },
  { to: '/admin/avaliacao', label: 'Programa de Avaliação' },
  { to: '/admin/financeiro', label: 'Financeiro' },
  { to: '/admin/aquisicao', label: 'Aquisição' },
  { to: '/admin/planos', label: 'Planos' },
  { to: '/admin/termos', label: 'Contratos e termos' },
  { to: '/admin/suporte', label: 'Suporte' },
  { to: '/admin/auditoria', label: 'Auditoria' },
  { to: '/admin/configuracoes', label: 'Configurações' },
]

/** Estrutura do painel: login próprio e navegação entre as áreas de gestão comercial. */
export function AdminLayout() {
  const { status, admin, signOut } = useAdminSession()

  if (status === 'loading') {
    return <LoadingState label="Carregando o painel…" />
  }

  if (status === 'guest' || admin === null) {
    return <AdminLoginPage />
  }

  return (
    <div className={styles.shell}>
      <header className={styles.header}>
        <div className={styles.brand}>
          <Brand />
          <span className={styles.badge}>
            <NissitechSymbol />
            Painel Nissitech
          </span>
        </div>
        <nav aria-label="Painel" className={styles.nav}>
          {LINKS.map((link) => (
            <NavLink
              key={link.to}
              to={link.to}
              end={link.end}
              className={({ isActive }) => (isActive ? styles.active : undefined)}
            >
              {link.label}
            </NavLink>
          ))}
        </nav>
        <div className={styles.user}>
          <span>
            {admin.name} · {admin.role_label}
            {admin.federated && <> · pela Nissitech Central</>}
          </span>
          <Button variant="subtle" icon="logout" onClick={() => void signOut()}>
            Sair
          </Button>
        </div>
      </header>
      <main id="conteudo" className={styles.main}>
        <Outlet />
      </main>
    </div>
  )
}
