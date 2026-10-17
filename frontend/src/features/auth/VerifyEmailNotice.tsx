import { useState } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { ApiError } from '../../lib/api/ApiError'
import { useSession } from '../session/SessionContext'
import { resendEmailVerification } from './authApi'
import { AuthLayout } from './AuthLayout'
import styles from './auth.module.css'

/** Exibido no lugar do app enquanto o e-mail não for confirmado. */
export function VerifyEmailNotice() {
  const { user, reload, signOut } = useSession()
  const [sending, setSending] = useState(false)
  const [feedback, setFeedback] = useState<{ tone: 'success' | 'danger'; text: string } | null>(
    null,
  )

  async function resend() {
    setSending(true)
    setFeedback(null)
    try {
      await resendEmailVerification()
      setFeedback({
        tone: 'success',
        text: 'Novo envio solicitado. O link costuma chegar em poucos minutos; confira também o spam.',
      })
    } catch (caught) {
      const error = caught instanceof ApiError ? caught : ApiError.network()
      setFeedback({ tone: 'danger', text: error.message })
    } finally {
      setSending(false)
    }
  }

  return (
    <AuthLayout
      title="Confirme seu e-mail"
      subtitle={`Solicitamos o envio de um link de confirmação para ${user?.email ?? 'o seu e-mail'}. Ele costuma chegar em poucos minutos (confira também o spam). Abra-o para liberar seus ganhos, custos e metas.`}
      footer={
        <button type="button" className={styles.linkButton} onClick={() => void signOut()}>
          Sair
        </button>
      }
    >
      <div className={styles.form}>
        {feedback && <Alert tone={feedback.tone}>{feedback.text}</Alert>}
        <Button fullWidth onClick={() => void reload()}>
          Já confirmei
        </Button>
        <Button variant="ghost" fullWidth loading={sending} onClick={() => void resend()}>
          Reenviar e-mail
        </Button>
      </div>
    </AuthLayout>
  )
}
