import type { ReactNode } from 'react'
import { Brand } from '../../components/brand/Brand'
import { CookieConsent, CookiePreferencesButton } from '../consent/CookieConsent'
import styles from './Funnel.module.css'

interface FunnelLayoutProps {
  step?: 1 | 2 | 3
  simulated?: boolean
  children: ReactNode
}

const STEPS = ['Seus dados', 'Pagamento', 'Ativação']

/**
 * Moldura das telas de contratação: marca, etapas, aviso de ambiente de
 * testes e preferências de cookies. Pensada para o navegador interno do
 * Instagram/Facebook no celular (uma coluna, ações grandes).
 */
export function FunnelLayout({ step, simulated = false, children }: FunnelLayoutProps) {
  return (
    <main className={styles.page}>
      <header className={styles.header}>
        <a href="/entrar" className={styles.brandLink} aria-label="N1Rota">
          <Brand />
        </a>
        {simulated && (
          <span className={styles.testBadge}>Ambiente de testes · sem cobrança real</span>
        )}
      </header>

      {step && (
        <ol className={styles.steps} aria-label="Etapas da contratação">
          {STEPS.map((label, index) => (
            <li
              key={label}
              className={
                index + 1 === step
                  ? styles.stepCurrent
                  : index + 1 < step
                    ? styles.stepDone
                    : styles.step
              }
              aria-current={index + 1 === step ? 'step' : undefined}
            >
              <span className={styles.stepNumber}>{index + 1}</span>
              {label}
            </li>
          ))}
        </ol>
      )}

      <div className={styles.body}>{children}</div>

      <footer className={styles.footer}>
        <span>N1Rota · Nissitech Soluções em Software LTDA.</span>
        <nav className={styles.small} aria-label="Documentos da contratação">
          <a href="/documentos/terms_of_use" target="_blank" rel="noopener noreferrer">
            Termos de Uso
          </a>
          {' · '}
          <a href="/documentos/subscription_contract" target="_blank" rel="noopener noreferrer">
            Contrato de Assinatura
          </a>
          {' · '}
          <a href="/documentos/privacy_policy" target="_blank" rel="noopener noreferrer">
            Política de Privacidade
          </a>
        </nav>
        <CookiePreferencesButton />
      </footer>
      <CookieConsent />
    </main>
  )
}
