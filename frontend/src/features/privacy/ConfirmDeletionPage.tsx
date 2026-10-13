import { useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { ApiError } from '../../lib/api/ApiError'
import { AuthLayout } from '../auth/AuthLayout'
import styles from '../auth/auth.module.css'
import { useSession } from '../session/SessionContext'
import { confirmAccountDeletion } from './privacyApi'

/**
 * Destino do link de exclusão. A exclusão exige um clique explícito: abrir o
 * link (inclusive por antivírus ou pré-visualização de e-mail) não exclui nada.
 */
export function ConfirmDeletionPage() {
  const [params] = useSearchParams()
  const { reload } = useSession()
  const token = params.get('token') ?? ''
  const [submitting, setSubmitting] = useState(false)
  const [done, setDone] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)

  async function confirm() {
    setSubmitting(true)
    setError(null)
    try {
      setDone(await confirmAccountDeletion(token))
      await reload()
    } catch (caught) {
      const apiError = caught instanceof ApiError ? caught : ApiError.network()
      setError(apiError.fieldError('token') ?? apiError.message)
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <AuthLayout
      title="Excluir conta"
      subtitle="Confirme a exclusão da sua conta do N1Rota."
      footer={
        <Link className={styles.link} to="/entrar">
          Voltar para o login
        </Link>
      }
    >
      {done ? (
        <Alert tone="success" title="Exclusão confirmada">
          {done}
        </Alert>
      ) : token.length !== 64 ? (
        <Alert tone="danger" title="Link incompleto">
          Abra o link exatamente como chegou no e-mail.
        </Alert>
      ) : (
        <div className={styles.form}>
          {error && <Alert tone="danger">{error}</Alert>}
          <Alert tone="warning">
            Ao confirmar, o acesso à conta é encerrado imediatamente. Esta ação não pode ser
            desfeita por aqui.
          </Alert>
          <Button variant="danger" fullWidth loading={submitting} onClick={() => void confirm()}>
            Confirmar exclusão da conta
          </Button>
        </div>
      )}
    </AuthLayout>
  )
}
