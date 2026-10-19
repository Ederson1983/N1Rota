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
  grantCourtesy,
  updateCourtesy,
  revokeEvaluation,
  cancelCourtesyRevocation,
  type CourtesyRevocationRow,
  type ImmediateRevocationReason,
  type EvaluationCandidate,
  type EvaluationGrantRow,
  type EvaluationStatus,
  type GrantKind,
  type CourtesyMonths,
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
const REVOCATION_LABELS = {
  pending: 'Aguardando envio do aviso; acesso mantido',
  failed: 'Falha no envio do aviso; acesso mantido',
  scheduled: 'Revogação agendada; acesso mantido até a data informada',
  canceled: 'Revogação cancelada',
  executed: 'Revogação executada',
  expired: 'Encerrada pela expiração natural ou término anterior da licença',
} as const

const DURATIONS: { value: '15' | '30'; label: string }[] = [
  { value: '15', label: '15 dias' },
  { value: '30', label: '30 dias' },
]

const COURTESY_DURATIONS = [
  { value: '6' as const, label: '6 meses' },
  { value: '12' as const, label: '12 meses' },
  { value: 'indefinite' as const, label: 'Prazo indeterminado' },
]
type Duration = '6' | '12' | 'indefinite'
const monthsFor = (value: Duration): CourtesyMonths =>
  value === 'indefinite' ? null : value === '6' ? 6 : 12
const durationLabel = (value: Duration) =>
  value === 'indefinite' ? 'Prazo indeterminado' : `${value} meses`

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
  const [kind, setKind] = useState<GrantKind>('evaluation')
  const [duration, setDuration] = useState<Duration>('6')
  const [grantReason, setGrantReason] = useState('')
  const [editing, setEditing] = useState<{
    row: EvaluationGrantRow
    mode: 'renew' | 'change'
  } | null>(null)
  const [editDuration, setEditDuration] = useState<Duration>('6')
  const [editReason, setEditReason] = useState('')
  const [busyEdit, setBusyEdit] = useState(false)
  const [confirmGrant, setConfirmGrant] = useState(false)
  const [granting, setGranting] = useState(false)
  const [revoking, setRevoking] = useState<EvaluationGrantRow | null>(null)
  const [reason, setReason] = useState('')
  const [busyRevoke, setBusyRevoke] = useState(false)
  const [revokeMode, setRevokeMode] = useState<'notice' | 'immediate'>('notice')
  const [exception, setException] = useState<ImmediateRevocationReason | ''>('')
  const [canceling, setCanceling] = useState<CourtesyRevocationRow | null>(null)
  const [cancelReason, setCancelReason] = useState('')
  const [busyCancel, setBusyCancel] = useState(false)

  function openRevocation(row: EvaluationGrantRow) {
    setRevoking(row)
    setRevokeMode('notice')
    setException('')
    setReason('')
  }

  function openRequest(row: EvaluationGrantRow) {
    return resource.data?.revocations?.find(
      (item) => item.grant_id === row.id && ['pending', 'failed', 'scheduled'].includes(item.state),
    )
  }

  async function cancelRevocation() {
    if (!canceling) return
    setBusyCancel(true)
    try {
      await cancelCourtesyRevocation(canceling.id, cancelReason.trim())
      toast.notify('Revogação cancelada. A cortesia foi mantida.', 'success')
      setCanceling(null)
      reload()
    } catch (caught) {
      toast.notify(
        caught instanceof ApiError ? caught.message : ApiError.network().message,
        'error',
      )
    } finally {
      setBusyCancel(false)
    }
  }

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
      if (kind === 'courtesy') {
        await grantCourtesy(candidate.user_id, monthsFor(duration), grantReason.trim())
      } else {
        await grantEvaluation(candidate.user_id, days === '15' ? 15 : 30)
      }
      toast.notify(
        kind === 'courtesy'
          ? `Licença gratuita liberada: ${durationLabel(duration)} para ${candidate.email}.`
          : `Acesso de avaliação liberado por ${days} dias para ${candidate.email}.`,
        'success',
      )
      setCandidate(await findEvaluationCandidate(candidate.email))
      reload()
      setGrantReason('')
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

  async function editCourtesy() {
    if (!editing) return
    setBusyEdit(true)
    try {
      await updateCourtesy(editing.row.id, editing.mode, monthsFor(editDuration), editReason.trim())
      toast.notify('Licença gratuita atualizada.', 'success')
      setEditing(null)
      setEditReason('')
      if (candidate) setCandidate(await findEvaluationCandidate(candidate.email))
      reload()
    } catch (caught) {
      toast.notify(
        caught instanceof ApiError ? caught.message : ApiError.network().message,
        'error',
      )
    } finally {
      setBusyEdit(false)
    }
  }

  async function revoke() {
    if (!revoking) return
    setBusyRevoke(true)
    try {
      await revokeEvaluation(
        revoking.id,
        reason.trim(),
        revoking.kind === 'courtesy'
          ? { mode: revokeMode, ...(revokeMode === 'immediate' && exception ? { exception } : {}) }
          : undefined,
      )
      toast.notify(
        revoking.kind === 'courtesy' && revokeMode === 'notice'
          ? 'Solicitação registrada. O prazo começa somente após o envio do aviso.'
          : `Acesso de ${revoking.user_email} revogado.`,
        'success',
      )
      setRevoking(null)
      setReason('')
      if (candidate?.email === revoking.user_email) {
        setCandidate(await findEvaluationCandidate(candidate.email))
      }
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
        : candidate.has_paid_access || (kind === 'courtesy' && candidate.has_open_subscription)
          ? 'A conta tem uma contratação paga em aberto; encerre-a antes de conceder acesso gratuito.'
          : candidate.current_grant?.status === 'active' ||
              candidate.current_grant?.status === 'pending'
            ? 'A conta já tem um acesso em vigor. Use as ações da concessão para alterá-lo.'
            : null

  return (
    <>
      <PageHeader
        title="Programa de Avaliação"
        subtitle="Avaliações e licenças gratuitas para contas reais, sem cobrança automática"
      />
      {resource.isLoading && <LoadingState label="Carregando o programa…" />}
      {resource.error && !resource.data && <ErrorState error={resource.error} onRetry={reload} />}
      {resource.data && (
        <div className={styles.stack}>
          {!resource.data.access_enforced && (
            <Alert tone="info">
              Cobrança desativada: todos os módulos estão liberados. As concessões registram a
              validade do acesso gratuito, sem gerar cobranças.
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
                O limite se aplica às avaliações de 15/30 dias. Licenças gratuitas não ocupam vagas.
                Ao encerrar um acesso, os dados da conta são preservados.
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
                <Fact label="Acesso concedido">
                  {candidate.current_grant
                    ? `${candidate.current_grant.kind === 'courtesy' ? 'Licença gratuita' : 'Avaliação'} · ${STATUS_LABELS[candidate.current_grant.status]} · ${candidate.current_grant.ends_at ? `até ${formatDateTime(candidate.current_grant.ends_at)}` : 'Prazo indeterminado'}`
                    : 'Nunca participou'}
                </Fact>
                <Fact label="Concessões anteriores">{candidate.grants_count}</Fact>
              </dl>
              {canManage && (
                <SelectField<GrantKind>
                  label="Tipo de acesso"
                  options={[
                    { value: 'evaluation', label: 'Avaliação' },
                    { value: 'courtesy', label: 'Licença gratuita' },
                  ]}
                  value={kind}
                  onChange={setKind}
                />
              )}
              {blockedReason ? (
                <Alert tone="info">{blockedReason}</Alert>
              ) : canManage ? (
                <div className={styles.statusForm}>
                  {kind === 'evaluation' ? (
                    <SelectField<'15' | '30'>
                      label="Duração"
                      options={DURATIONS}
                      value={days}
                      onChange={setDays}
                    />
                  ) : (
                    <>
                      <SelectField<Duration>
                        label="Prazo da licença"
                        options={COURTESY_DURATIONS}
                        value={duration}
                        onChange={setDuration}
                      />
                      <TextField
                        label="Justificativa da licença (fica na auditoria)"
                        required
                        minLength={3}
                        maxLength={300}
                        value={grantReason}
                        onChange={(event) => setGrantReason(event.target.value)}
                      />
                    </>
                  )}
                  <Button
                    onClick={() => setConfirmGrant(true)}
                    disabled={
                      kind === 'evaluation'
                        ? resource.data.slots.available === 0
                        : grantReason.trim().length < 3
                    }
                  >
                    {kind === 'courtesy'
                      ? 'Conceder licença gratuita'
                      : 'Conceder acesso de avaliação'}
                  </Button>
                  {kind === 'evaluation' && resource.data.slots.available === 0 && (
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
                          {resource.data?.revocations
                            ?.filter((item) => item.grant_id === row.id)
                            .map((item) => (
                              <div key={item.id}>
                                <small>{REVOCATION_LABELS[item.state]}</small>
                                <small>
                                  Solicitado por {item.requested_by_name}: {item.reason}
                                </small>
                                <small>
                                  Notificação:{' '}
                                  {item.notification_status === 'sent'
                                    ? 'enviada'
                                    : item.notification_status === 'failed'
                                      ? 'falhou'
                                      : 'pendente'}{' '}
                                  · Tentativas: {item.notification_attempts}
                                </small>
                                {item.notice_at && (
                                  <small>Aviso enviado em {formatDateTime(item.notice_at)}</small>
                                )}
                                {item.effective_at && (
                                  <small>Revogação em {formatDateTime(item.effective_at)}</small>
                                )}
                              </div>
                            ))}
                        </td>
                        <td>
                          {row.kind === 'courtesy'
                            ? `Licença gratuita · ${row.ends_at ? 'Prazo determinado' : 'Prazo indeterminado'}`
                            : `Avaliação · ${row.days} dias`}
                          <small>
                            {formatDateTime(row.starts_at)} →{' '}
                            {row.ends_at ? formatDateTime(row.ends_at) : 'Prazo indeterminado'}
                          </small>
                          {row.grant_reason && <small>Justificativa: {row.grant_reason}</small>}
                        </td>
                        <td>
                          Concedido por {row.granted_by}
                          {row.revoked_by && <small>Revogado por {row.revoked_by}</small>}
                        </td>
                        <td>{row.feedback_versions}</td>
                        {canManage && (
                          <td>
                            {row.status === 'active' && !openRequest(row) && (
                              <>
                                {row.kind === 'courtesy' && (
                                  <>
                                    {row.ends_at && (
                                      <Button
                                        variant="ghost"
                                        onClick={() => {
                                          setEditing({ row, mode: 'renew' })
                                          setEditDuration('6')
                                          setEditReason('')
                                        }}
                                      >
                                        Renovar
                                      </Button>
                                    )}
                                    <Button
                                      variant="ghost"
                                      onClick={() => {
                                        setEditing({ row, mode: 'change' })
                                        setEditDuration(
                                          row.months === 12
                                            ? '12'
                                            : row.months === 6
                                              ? '6'
                                              : 'indefinite',
                                        )
                                        setEditReason('')
                                      }}
                                    >
                                      Alterar prazo
                                    </Button>
                                  </>
                                )}
                                <Button variant="ghost" onClick={() => openRevocation(row)}>
                                  Revogar
                                </Button>
                              </>
                            )}
                            {openRequest(row) && (
                              <Button
                                variant="ghost"
                                onClick={() => {
                                  setCanceling(openRequest(row) ?? null)
                                  setCancelReason('')
                                }}
                              >
                                Cancelar revogação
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
        title={kind === 'courtesy' ? 'Conceder licença gratuita' : 'Conceder acesso de avaliação'}
        description={
          kind === 'courtesy'
            ? `${candidate?.email ?? ''} receberá licença gratuita: ${durationLabel(duration)}. Não haverá cobrança nem conversão automática em assinatura paga. Justificativa: ${grantReason.trim()}`
            : resource.data?.access_enforced
              ? `${candidate?.email ?? ''} terá acesso completo por ${days} dias, sem cobrança. O acesso não se renova nem vira assinatura automaticamente.`
              : `${candidate?.email ?? ''} participará do Programa de Avaliação por ${days} dias, sem cobrança. O período não se renova nem vira assinatura automaticamente.`
        }
        confirmLabel="Conceder"
        busy={granting}
        onConfirm={() => void grant()}
        onCancel={() => setConfirmGrant(false)}
      />

      {editing && (
        <Card
          title={`${editing.mode === 'renew' ? 'Renovar licença' : 'Alterar prazo'} de ${editing.row.user_email}`}
          titleId="courtesy-edit-title"
        >
          <p className={styles.muted}>
            {editing.mode === 'renew'
              ? 'A renovação acrescenta o prazo ao término atual da licença.'
              : 'A alteração recalcula o término a partir do início original da licença. Para antecipar o encerramento, use Revogar com aviso prévio.'}{' '}
            Não gera cobrança; os dados são preservados.
          </p>
          <form
            className={styles.statusForm}
            onSubmit={(event) => {
              event.preventDefault()
              void editCourtesy()
            }}
          >
            <SelectField<Duration>
              label="Novo prazo"
              options={
                editing.mode === 'renew'
                  ? COURTESY_DURATIONS.filter((item) => item.value !== 'indefinite')
                  : COURTESY_DURATIONS
              }
              value={editDuration}
              onChange={setEditDuration}
            />
            <TextField
              label="Justificativa da alteração (fica na auditoria)"
              required
              minLength={3}
              maxLength={300}
              value={editReason}
              onChange={(event) => setEditReason(event.target.value)}
            />
            <div className={styles.actionsRow}>
              <Button type="submit" loading={busyEdit} disabled={editReason.trim().length < 3}>
                Confirmar alteração
              </Button>
              <Button variant="ghost" onClick={() => setEditing(null)}>
                Cancelar
              </Button>
            </div>
          </form>
        </Card>
      )}

      {revoking && (
        <Card title={`Revogar acesso de ${revoking.user_email}`} titleId="evaluation-revoke-title">
          <form
            className={styles.statusForm}
            onSubmit={(event) => {
              event.preventDefault()
              void revoke()
            }}
          >
            {revoking.kind === 'courtesy' && (
              <>
                <SelectField<'notice' | 'immediate'>
                  label="Forma de revogação"
                  value={revokeMode}
                  onChange={setRevokeMode}
                  options={[
                    { value: 'notice', label: 'Com aviso prévio de pelo menos 7 dias' },
                    { value: 'immediate', label: 'Imediata por exceção justificada' },
                  ]}
                />
                {revokeMode === 'notice' ? (
                  <p>
                    O acesso completo permanece ativo. Os 7 dias começam somente após o envio
                    confirmado do e-mail; falhas não revogam a cortesia.
                  </p>
                ) : (
                  <SelectField<ImmediateRevocationReason | ''>
                    label="Hipótese de revogação imediata"
                    value={exception}
                    onChange={setException}
                    options={[
                      { value: '', label: 'Selecione a hipótese' },
                      { value: 'fraud', label: 'Fraude' },
                      { value: 'abuse', label: 'Abuso' },
                      { value: 'security', label: 'Necessidade de segurança' },
                    ]}
                  />
                )}
              </>
            )}
            <TextField
              label="Motivo (fica na auditoria)"
              required
              minLength={3}
              maxLength={300}
              value={reason}
              onChange={(event) => setReason(event.target.value)}
            />
            <div className={styles.actionsRow}>
              <Button
                type="submit"
                loading={busyRevoke}
                disabled={
                  reason.trim().length < 3 ||
                  (revoking.kind === 'courtesy' && revokeMode === 'immediate' && !exception)
                }
              >
                {revoking.kind === 'courtesy' && revokeMode === 'notice'
                  ? 'Solicitar aviso e revogação'
                  : 'Revogar acesso'}
              </Button>
              <Button variant="ghost" onClick={() => setRevoking(null)}>
                Cancelar
              </Button>
            </div>
          </form>
        </Card>
      )}
      {canceling && (
        <Card title="Cancelar revogação da cortesia" titleId="courtesy-cancel-title">
          <form
            className={styles.statusForm}
            onSubmit={(event) => {
              event.preventDefault()
              void cancelRevocation()
            }}
          >
            <TextField
              label="Justificativa do cancelamento"
              required
              minLength={3}
              maxLength={300}
              value={cancelReason}
              onChange={(event) => setCancelReason(event.target.value)}
            />
            <Button type="submit" loading={busyCancel} disabled={cancelReason.trim().length < 3}>
              Confirmar cancelamento da revogação
            </Button>
            <Button variant="ghost" onClick={() => setCanceling(null)}>
              Voltar
            </Button>
          </form>
        </Card>
      )}
    </>
  )
}
