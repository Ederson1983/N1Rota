import type { ReactNode } from 'react'
import { Brand } from '../../components/brand/Brand'
import styles from './AuthLayout.module.css'

const COPYRIGHT_YEAR = new Date().getFullYear()

interface AuthLayoutProps {
  /** Marca do topo: por padrão a do produto N1Rota; o painel usa a da Nissitech. */
  brand?: ReactNode
  title: string
  subtitle: string
  children: ReactNode
  footer: ReactNode
}

/** Card central inspirado na tela de setup do Rota Livre. */
export function AuthLayout({ title, subtitle, children, footer, brand }: AuthLayoutProps) {
  return (
    <main className={styles.page}>
      <div className={styles.brand}>{brand ?? <Brand size="lg" />}</div>
      <section className={styles.card} aria-labelledby="auth-title">
        <h1 id="auth-title" className={styles.title}>
          {title}
        </h1>
        <p className={styles.subtitle}>{subtitle}</p>
        {children}
      </section>
      <div className={styles.footer}>{footer}</div>
      <p className={styles.company}>
        © {COPYRIGHT_YEAR} Nissitech Soluções em Software. Todos os direitos reservados.
      </p>
    </main>
  )
}
