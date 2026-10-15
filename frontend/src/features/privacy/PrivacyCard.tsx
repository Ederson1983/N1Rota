import { useCallback, useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { TextField } from '../../components/ui/Field'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { SUPPORT_EMAIL, supportMailto } from '../../lib/support'
import { useAuthenticatedSession } from '../session/SessionContext'
import {
  downloadDataCopy,
  downloadLegalReceipt,
  fetchLegalAcceptances,
  fetchPrivacyState,
  requestAccountDeletion,
} from './privacyApi'
import styles from './PrivacyCard.module.css'

/** Direitos do titular (LGPD): cópia dos dados e exclusão da conta. */
export function PrivacyCard() {
  const { notify } = useToast()
  const { tenant } = useAuthenticatedSession()
  const [refreshToken, setRefreshToken] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchPrivacyState(signal), [])
  const state = useApiResource(loader, refreshToken)
  const acceptancesLoader = useCallback((signal: AbortSignal) => fetchLegalAcceptances(signal), [])
  const acceptances = useApiResource(acceptancesLoader)
  const [downloading, setDownloading] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)
  const date = (iso: string) =>
    new Intl.DateTimeFormat('pt-BR', {
      dateStyle: 'short',
      timeStyle: 'short',
      timeZone: tenant.timezone,
    }).format(new Date(iso))

  async function handleCopy() {
    setDownloading(true)
    try {
      await downloadDataCopy()
      notify('Cópia dos seus dados gerada.')
      setRefreshToken((token) => token + 1)
    } catch (caught) {
      notify(
        caught instanceof ApiError ? caught.message : 'Não foi possível gerar a cópia.',
        'error',
      )
    } finally {
      setDownloading(false)
    }
  }

  async function handleDeletion(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await requestAccountDeletion(password)
      setPassword('')
      setDeleting(false)
      setRefreshToken((token) => token + 1)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSubmitting(false)
    }
  }

  const pendingDeletion = state.data?.deletion ?? null
  const hasSubscription = state.data?.open_subscription ?? false

  return (
    <Card title="Privacidade e dados" titleId="privacy-title">
      <div className={styles.block}>
        <h3 className={styles.heading}>Cópia dos meus dados</h3>
        <p className={styles.text}>
          Baixe um documento em PDF com tudo o que está registrado na sua conta: cadastro, perfis,
          ganhos, custos, despesas, dívidas, metas, veículo e assinatura.
        </p>
        {state.data?.last_copy_at && (
          <p className={styles.hint}>Última cópia gerada em {date(state.data.last_copy_at)}.</p>
        )}
        <Button
          variant="ghost"
          icon="report"
          loading={downloading}
          onClick={() => void handleCopy()}
        >
          Baixar cópia dos meus dados
        </Button>
        <p className={styles.hint}>
          Precisa levar os dados para outro serviço? Peça o arquivo para transferência pelo e-mail{' '}
          <a href={supportMailto('Portabilidade de dados N1Rota')}>{SUPPORT_EMAIL}</a>.
        </p>
      </div>

      {acceptances.data && acceptances.data.length > 0 && (
        <div className={styles.block}>
          <h3 className={styles.heading}>Documentos aceitos</h3>
          <ul className={styles.list}>
            {acceptances.data.map((acceptance) => (
              <li key={acceptance.id} className={styles.text}>
                {acceptance.title} (versão {acceptance.version}) — aceito em{' '}
                {date(acceptance.accepted_at)}
              </li>
            ))}
          </ul>
          <Button
            variant="ghost"
            icon="report"
            onClick={() =>
              void downloadLegalReceipt().catch(() =>
                notify('Não foi possível gerar o comprovante.', 'error'),
              )
            }
          >
            Baixar comprovante de aceite
          </Button>
        </div>
      )}

      <div className={styles.block}>
        <h3 className={styles.heading}>Excluir minha conta</h3>
        {pendingDeletion ? (
          <Alert tone="info" title="Aguardando a sua confirmação">
            Enviamos um link ao seu e-mail em {date(pendingDeletion.requested_at)}. A conta só é
            excluída depois que você abrir o link, válido até {date(pendingDeletion.expires_at)}. Se
            o e-mail não chegar, solicite de novo.
          </Alert>
        ) : null}
        {deleting ? (
          <form className={styles.form} onSubmit={handleDeletion} noValidate>
            <Alert tone="warning" title="Antes de continuar">
              <ul className={styles.list}>
                <li>
                  Depois da confirmação por e-mail, o acesso é encerrado em todos os dispositivos.
                </li>
                {hasSubscription && (
                  <li>
                    Sua assinatura é cancelada na mesma hora, sem novas cobranças e sem reembolso
                    automático do período em andamento.
                  </li>
                )}
                <li>
                  Seus lançamentos financeiros e de veículo são apagados. Registros de cobrança
                  podem ser mantidos pelo prazo exigido em lei.
                </li>
                <li>Se quiser guardar seus dados, baixe a cópia antes.</li>
              </ul>
            </Alert>
            <TextField
              label="Confirme com a sua senha"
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
                Enviar link de confirmação
              </Button>
              <Button type="button" variant="subtle" onClick={() => setDeleting(false)}>
                Voltar
              </Button>
            </div>
          </form>
        ) : (
          <>
            <p className={styles.text}>
              A exclusão é feita em duas etapas: sua senha agora e a confirmação por um link enviado
              ao seu e-mail.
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
