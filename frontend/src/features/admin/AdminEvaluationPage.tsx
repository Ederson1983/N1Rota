import { useCallback, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { SelectField, TextField } from '../../components/ui/Field'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { Fact } from './AdminShared'
import { useAdminResource } from './adminHooks'
import { useAdminSession } from './AdminSessionContext'
import {
  fetchEvaluationOverview,
  findEvaluationCandidate,
  grantEvaluation,
  revokeEvaluation,
  type EvaluationCandidate,
  type EvaluationGrantRow,
  type EvaluationStatus,
} from './evaluationApi'
import { ACCOUNT_STATUS_LABELS, SUBSCRIPTION_LABELS, formatDateTime } from './labels'
import styles from './AdminPages.module.css'

const STATUS_LABELS: Record<EvaluationStatus, string> = {
  pending: 'Pendente',
  active: 'Ativo',
  expired: 'Expirado',
  revoked: 'Revogado',
}

const STATUS_PILL: Record<EvaluationStatus, string> = {
  pending: styles.pillWarn,
  active: styles.pillOk,
  expired: '',
  revoked: styles.pillBad,
}

const FEATURES_LABELS = { yes: 'Sim', partial: 'Parcialmente', no: 'Não' } as const

const DURATIONS: { value: '15' | '30'; label: string }[] = [
  { value: '15', label: '15 dias' },
  { value: '30', label: '30 dias' },
]

function stars(value: number): string {
  return `${'★'.repeat(value)}${'☆'.repeat(5 - value)} (${value}/5)`
}

/**
 * Programa de Avaliação: acesso experimental a contas reais já cadastradas
 * (15 ou 30 dias, sem cobrança, sem renovação), com limite de vagas
 * simultâneas aplicado no servidor. As avaliações são somente leitura aqui.
 */
export function AdminEvaluationPage() {
  const { admin } = useAdminSession()
  const toast = useToast()
  const [refresh, setRefresh] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchEvaluationOverview(signal), [])
  const resource = useAdminResource(loader, refresh)
  const canManage = admin?.permissions.includes('manage_evaluations') ?? false
  const reload = () => setRefresh((value) => value + 1)

  const [email, setEmail] = useState('')
  const [searching, setSearching] = useState(false)
  const [candidate, setCandidate] = useState<EvaluationCandidate | null>(null)
  const [lookupError, setLookupError] = useState<string | null>(null)
  const [days, setDays] = useState<'15' | '30'>('30')
  const [confirmGrant, setConfirmGrant] = useState(false)
  const [granting, setGranting] = useState(false)
  const [revoking, setRevoking] = useState<EvaluationGrantRow | null>(null)
  const [reason, setReason] = useState('')
  const [busyRevoke, setBusyRevoke] = useState(false)

  async function lookup(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSearching(true)
    setLookupError(null)
    setCandidate(null)
    try {
      setCandidate(await findEvaluationCandidate(email.trim()))
    } catch (caught) {
      setLookupError(caught instanceof ApiError ? caught.message : ApiError.network().message)
    } finally {
      setSearching(false)
    }
  }

  async function grant() {
    if (!candidate) return
    setGranting(true)
    try {
      await grantEvaluation(candidate.user_id, days === '15' ? 15 : 30)
      toast.notify(
        `Acesso de avaliação liberado por ${days} dias para ${candidate.email}.`,
        'success',
      )
      setCandidate(await findEvaluationCandidate(candidate.email))
      reload()
    } catch (caught) {
      toast.notify(
        caught instanceof ApiError ? caught.message : ApiError.network().message,
        'error',
      )
    } finally {
      setGranting(false)
      setConfirmGrant(false)
    }
  }

  async function revoke() {
    if (!revoking) return
    setBusyRevoke(true)
    try {
      await revokeEvaluation(revoking.id, reason.trim())
      toast.notify(`Acesso de ${revoking.user_email} revogado.`, 'success')
      setRevoking(null)
      setReason('')
      reload()
    } catch (caught) {
      toast.notify(
        caught instanceof ApiError ? caught.message : ApiError.network().message,
        'error',
      )
    } finally {
      setBusyRevoke(false)
    }
  }

  const blockedReason = !candidate
    ? null
    : !candidate.email_verified
      ? 'A conta ainda não confirmou o e-mail: peça para concluir a confirmação antes.'
      : candidate.user_status !== 'active'
        ? 'A conta não está ativa.'
        : candidate.has_paid_access
          ? 'A conta já tem assinatura ativa; não há o que liberar.'
          : candidate.current_grant?.status === 'active'
            ? 'A conta já tem um acesso de avaliação em vigor.'
            : null

  return (
    <>
      <PageHeader
        title="Programa de Avaliação"
        subtitle="Acesso experimental para contas reais, sem cobrança e sem renovação automática"
      />
      {resource.isLoading && <LoadingState label="Carregando o programa…" />}
      {resource.error && !resource.data && <ErrorState error={resource.error} onRetry={reload} />}
      {resource.data && (
        <div className={styles.stack}>
          {!resource.data.access_enforced && (
            <Alert tone="info">
              Cobrança desativada: o período registra a participação e as avaliações, sem alterar o
              acesso das contas.
            </Alert>
          )}
          <div className={styles.columns}>
            <Card title="Vagas" titleId="evaluation-slots-title">
              <dl className={styles.facts}>
                <Fact label="Acessos ativos">
                  {`${resource.data.slots.active} de ${resource.data.slots.max}`}
                </Fact>
                <Fact label="Vagas disponíveis">{resource.data.slots.available}</Fact>
              </dl>
              <p className={styles.muted}>
                Vagas voltam a ficar livres quando um acesso expira ou é revogado; os dados da conta
                são preservados.
              </p>
            </Card>
            <Card title="Localizar conta" titleId="evaluation-lookup-title">
              <form className={styles.statusForm} onSubmit={lookup}>
                <TextField
                  label="E-mail usado no cadastro"
                  type="email"
                  required
                  value={email}
                  onChange={(event) => setEmail(event.target.value)}
                />
                <Button type="submit" variant="subtle" loading={searching}>
                  Localizar
                </Button>
              </form>
              {lookupError && <Alert tone="info">{lookupError}</Alert>}
            </Card>
          </div>

          {candidate && (
            <Card title="Conta encontrada" titleId="evaluation-candidate-title">
              <dl className={styles.facts}>
                <Fact label="Nome">{candidate.name}</Fact>
                <Fact label="E-mail">{candidate.email}</Fact>
                <Fact label="Situação">
                  {ACCOUNT_STATUS_LABELS[candidate.user_status] ?? candidate.user_status}
                </Fact>
                <Fact label="E-mail confirmado">{candidate.email_verified ? 'Sim' : 'Não'}</Fact>
                <Fact label="Assinatura">
                  {candidate.subscription_status === 'none'
                    ? 'Nenhuma'
                    : (SUBSCRIPTION_LABELS[candidate.subscription_status] ??
                      candidate.subscription_status)}
                </Fact>
                <Fact label="Avaliação">
                  {candidate.current_grant
                    ? `${STATUS_LABELS[candidate.current_grant.status]} · até ${formatDateTime(candidate.current_grant.ends_at)}`
                    : 'Nunca participou'}
                </Fact>
                <Fact label="Concessões anteriores">{candidate.grants_count}</Fact>
              </dl>
              {blockedReason ? (
                <Alert tone="info">{blockedReason}</Alert>
              ) : canManage ? (
                <div className={styles.statusForm}>
                  <SelectField<'15' | '30'>
                    label="Duração"
                    options={DURATIONS}
                    value={days}
                    onChange={setDays}
                  />
                  <Button
                    onClick={() => setConfirmGrant(true)}
                    disabled={resource.data.slots.available === 0}
                  >
                    Conceder acesso de avaliação
                  </Button>
                  {resource.data.slots.available === 0 && (
                    <p className={styles.muted}>Sem vagas no momento.</p>
                  )}
                </div>
              ) : (
                <p className={styles.muted}>Seu papel no painel permite apenas consultar.</p>
              )}
            </Card>
          )}

          <Card title="Concessões" titleId="evaluation-grants-title">
            {resource.data.grants.length === 0 ? (
              <EmptyState icon="handshake" title="Nenhuma concessão ainda" />
            ) : (
              <div className={styles.tableWrap}>
                <table className={styles.table}>
                  <thead>
                    <tr>
                      <th scope="col">Participante</th>
                      <th scope="col">Situação</th>
                      <th scope="col">Período</th>
                      <th scope="col">Responsável</th>
                      <th scope="col">Avaliações</th>
                      {canManage && <th scope="col">Ações</th>}
                    </tr>
                  </thead>
                  <tbody>
                    {resource.data.grants.map((row) => (
                      <tr key={row.id}>
                        <td>
                          {row.user_name}
                          <small>{row.user_email}</small>
                        </td>
                        <td>
                          <span className={`${styles.pill} ${STATUS_PILL[row.status]}`}>
                            {STATUS_LABELS[row.status]}
                          </span>
                          {row.revoke_reason && <small>{row.revoke_reason}</small>}
                        </td>
                        <td>
                          {row.days} dias
                          <small>
                            {formatDateTime(row.starts_at)} → {formatDateTime(row.ends_at)}
                          </small>
                        </td>
                        <td>
                          Concedido por {row.granted_by}
                          {row.revoked_by && <small>Revogado por {row.revoked_by}</small>}
                        </td>
                        <td>{row.feedback_versions}</td>
                        {canManage && (
                          <td>
                            {row.status === 'active' && (
                              <Button variant="ghost" onClick={() => setRevoking(row)}>
                                Revogar
                              </Button>
                            )}
                          </td>
                        )}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </Card>

          <Card title="Avaliações recebidas" titleId="evaluation-feedback-title">
            <p className={styles.muted}>
              Somente leitura. Cada envio do participante é uma nova versão; nada é publicado sem
              autorização específica.
            </p>
            {resource.data.feedback.length === 0 ? (
              <EmptyState icon="report" title="Nenhuma avaliação recebida" />
            ) : (
              <ul className={styles.list}>
                {resource.data.feedback.map((item) => (
                  <li key={item.id}>
                    <dl className={styles.facts}>
                      <Fact label="Participante">
                        {item.user_name} · {item.user_email}
                      </Fact>
                      <Fact label="Versão">
                        {item.version} · {formatDateTime(item.created_at)}
                      </Fact>
                      <Fact label="Avaliação geral">{stars(item.overall)}</Fact>
                      <Fact label="Facilidade de uso">{stars(item.ease)}</Fact>
                      <Fact label="Funcionalidades atenderam">
                        {FEATURES_LABELS[item.features]}
                      </Fact>
                    </dl>
                    {item.difficulties && (
                      <p className={styles.preWrap}>
                        <strong>Dificuldades:</strong> {item.difficulties}
                      </p>
                    )}
                    {item.suggestions && (
                      <p className={styles.preWrap}>
                        <strong>Sugestões:</strong> {item.suggestions}
                      </p>
                    )}
                    {item.comment && (
                      <p className={styles.preWrap}>
                        <strong>Comentário:</strong> {item.comment}
                      </p>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      )}

      <ConfirmDialog
        open={confirmGrant}
        title="Conceder acesso de avaliação"
        description={
          resource.data?.access_enforced
            ? `${candidate?.email ?? ''} terá acesso completo por ${days} dias, sem cobrança. O acesso não se renova nem vira assinatura automaticamente.`
            : `${candidate?.email ?? ''} participará do Programa de Avaliação por ${days} dias, sem cobrança. O período não se renova nem vira assinatura automaticamente.`
        }
        confirmLabel="Conceder"
        busy={granting}
        onConfirm={() => void grant()}
        onCancel={() => setConfirmGrant(false)}
      />

      {revoking && (
        <Card title={`Revogar acesso de ${revoking.user_email}`} titleId="evaluation-revoke-title">
          <form
            className={styles.statusForm}
            onSubmit={(event) => {
              event.preventDefault()
              void revoke()
            }}
          >
            <TextField
              label="Motivo (fica na auditoria)"
              required
              minLength={3}
              maxLength={300}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
            <div className={styles.actionsRow}>
              <Button type="submit" loading={busyRevoke} disabled={reason.trim().length < 3}>
                Revogar acesso
              </Button>
              <Button variant="ghost" onClick={() => setRevoking(null)}>
                Cancelar
              </Button>
            </div>
          </form>
        </Card>
      )}
    </>
  )
}
