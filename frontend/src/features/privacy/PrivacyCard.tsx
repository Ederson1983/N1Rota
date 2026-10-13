import { useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { TextField } from '../../components/ui/Field'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { exportMyData, requestAccountDeletion } from './privacyApi'
import styles from './PrivacyCard.module.css'

/** Direitos do titular (LGPD): exportação dos dados e exclusão da conta. */
export function PrivacyCard() {
  const { notify } = useToast()
  const [exporting, setExporting] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)
  const [sentMessage, setSentMessage] = useState<string | null>(null)

  async function handleExport() {
    setExporting(true)
    try {
      await exportMyData()
      notify('Arquivo com os seus dados gerado.')
    } catch (caught) {
      notify(caught instanceof ApiError ? caught.message : 'Não foi possível exportar.', 'error')
    } finally {
      setExporting(false)
    }
  }

  async function handleDeletion(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      setSentMessage(await requestAccountDeletion(password))
      setPassword('')
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <Card title="Privacidade e dados" titleId="privacy-title">
      <div className={styles.block}>
        <h3 className={styles.heading}>Exportar meus dados</h3>
        <p className={styles.text}>
          Baixe um arquivo JSON com todos os dados da sua conta: cadastro, perfis, ganhos, custos,
          despesas, dívidas, metas, veículo e assinatura.
        </p>
        <Button
          variant="ghost"
          icon="report"
          loading={exporting}
          onClick={() => void handleExport()}
        >
          Exportar meus dados
        </Button>
      </div>

      <div className={styles.block}>
        <h3 className={styles.heading}>Excluir minha conta</h3>
        {sentMessage ? (
          <Alert tone="info" title="Confirme pelo e-mail">
            {sentMessage}
          </Alert>
        ) : deleting ? (
          <form className={styles.form} onSubmit={handleDeletion} noValidate>
            <Alert tone="warning">
              Após a confirmação por e-mail, o acesso à conta é encerrado. Exporte seus dados antes,
              se quiser guardá-los.
            </Alert>
            <TextField
              label="Senha atual"
              type="password"
              autoComplete="current-password"
              required
              value={password}
              error={error?.fieldError('password')}
              onChange={(event) => setPassword(event.target.value)}
            />
            {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
            <div className={styles.actions}>
              <Button type="submit" variant="danger" loading={submitting}>
                Solicitar exclusão
              </Button>
              <Button type="button" variant="subtle" onClick={() => setDeleting(false)}>
                Cancelar
              </Button>
            </div>
          </form>
        ) : (
          <>
            <p className={styles.text}>
              A exclusão exige sua senha e a confirmação por um link enviado ao seu e-mail.
            </p>
            <Button variant="subtle" icon="trash" onClick={() => setDeleting(true)}>
              Excluir minha conta
            </Button>
          </>
        )}
      </div>
    </Card>
  )
}
