import { useEffect, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { Checkbox } from '../../components/ui/Checkbox'
import { useModalDialog } from '../../lib/hooks/useModalDialog'
import {
  onConsentChange,
  readConsent,
  saveConsent,
  type ConsentChoice,
} from '../../lib/tracking/consent'
import styles from './CookieConsent.module.css'

const OPEN_EVENT = 'n1rota:open-cookie-preferences'

/**
 * Aviso de cookies das páginas de contratação. Sem escolha registrada, só
 * o necessário funciona: nenhuma tag de medição ou publicidade é carregada.
 * "Recusar" e "Aceitar" têm o mesmo destaque.
 */
export function CookieConsent() {
  const [choice, setChoice] = useState<ConsentChoice | null>(() => readConsent())
  const [preferencesOpen, setPreferencesOpen] = useState(false)

  useEffect(() => onConsentChange(setChoice), [])
  useEffect(() => {
    const open = () => setPreferencesOpen(true)
    window.addEventListener(OPEN_EVENT, open)
    return () => window.removeEventListener(OPEN_EVENT, open)
  }, [])

  return (
    <>
      {choice === null && !preferencesOpen && (
        <section className={styles.banner} aria-labelledby="cookie-banner-title">
          <h2 id="cookie-banner-title" className={styles.title}>
            Cookies e medição
          </h2>
          <p className={styles.text}>
            Usamos cookies necessários para a contratação funcionar. Com a sua permissão, também
            medimos visitas e usamos ferramentas de anúncios (Meta e Google) para entender quais
            campanhas trazem resultado. Você pode mudar a escolha quando quiser.
          </p>
          <div className={styles.actions}>
            <Button
              variant="ghost"
              onClick={() => saveConsent({ analytics: false, advertising: false })}
            >
              Recusar opcionais
            </Button>
            <Button variant="ghost" onClick={() => setPreferencesOpen(true)}>
              Personalizar
            </Button>
            <Button
              variant="ghost"
              onClick={() => saveConsent({ analytics: true, advertising: true })}
            >
              Aceitar todos
            </Button>
          </div>
        </section>
      )}
      <PreferencesDialog
        key={preferencesOpen ? 'aberto' : 'fechado'}
        open={preferencesOpen}
        current={choice}
        onClose={() => setPreferencesOpen(false)}
      />
    </>
  )
}

/** Link para revisar a escolha (rodapé). */
export function CookiePreferencesButton() {
  return (
    <button
      type="button"
      className={styles.linkButton}
      onClick={() => window.dispatchEvent(new Event(OPEN_EVENT))}
    >
      Preferências de cookies
    </button>
  )
}

function PreferencesDialog({
  open,
  current,
  onClose,
}: {
  open: boolean
  current: ConsentChoice | null
  onClose(): void
}) {
  const ref = useModalDialog(open)
  const [analytics, setAnalytics] = useState(current?.analytics ?? false)
  const [advertising, setAdvertising] = useState(current?.advertising ?? false)

  return (
    <dialog
      ref={ref}
      className={styles.dialog}
      aria-labelledby="cookie-preferences-title"
      onClose={onClose}
    >
      <h2 id="cookie-preferences-title" className={styles.title}>
        Preferências de cookies
      </h2>
      <div className={styles.options}>
        <Checkbox
          label="Necessários (sempre ativos)"
          description="Sessão, segurança e etapas da contratação."
          checked
          onChange={() => undefined}
        />
        <Checkbox
          label="Medição"
          description="Contagem de visitas à página de vendas, sem identificar você."
          checked={analytics}
          onChange={setAnalytics}
        />
        <Checkbox
          label="Publicidade"
          description="Meta Pixel e Google tag, para medir e melhorar campanhas de anúncios."
          checked={advertising}
          onChange={setAdvertising}
        />
      </div>
      <div className={styles.actions}>
        <Button variant="ghost" onClick={onClose}>
          Cancelar
        </Button>
        <Button
          onClick={() => {
            saveConsent({ analytics, advertising })
            onClose()
          }}
        >
          Salvar escolha
        </Button>
      </div>
    </dialog>
  )
}
