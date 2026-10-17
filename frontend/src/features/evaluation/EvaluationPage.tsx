import { useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { ChoiceCards } from '../../components/ui/ChoiceCards'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { SUPPORT_WHATSAPP_URL } from '../../lib/support'
import { useEvaluation } from './EvaluationContext'
import {
  submitFeedback,
  type EvaluationFeedback,
  type FeaturesAnswer,
  type FeedbackInput,
} from './evaluationApi'
import { StarRating } from './StarRating'
import styles from './Evaluation.module.css'

const TEXT_MAX = 2000

const FEATURE_CHOICES: { value: FeaturesAnswer; label: string }[] = [
  { value: 'yes', label: 'Sim' },
  { value: 'partial', label: 'Parcialmente' },
  { value: 'no', label: 'Não' },
]

const TEXT_FIELDS = [
  ['difficulties', 'Dificuldades', 'Problemas que você encontrou'],
  ['suggestions', 'Sugestões', 'O que poderia melhorar'],
  ['comment', 'Comentário final (opcional)', 'Sua opinião geral sobre o N1Rota'],
] as const

function formatDateTime(iso: string): string {
  return new Date(iso).toLocaleString('pt-BR', {
    timeZone: 'America/Sao_Paulo',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function initialForm(latest: EvaluationFeedback | null): FeedbackInput {
  return {
    overall: latest?.overall ?? 0,
    ease: latest?.ease ?? 0,
    features: latest?.features ?? 'yes',
    difficulties: latest?.difficulties ?? '',
    suggestions: latest?.suggestions ?? '',
    comment: latest?.comment ?? '',
  }
}

/** "Avaliar o N1Rota": situação do acesso de avaliação e envio da avaliação. */
export function EvaluationPage() {
  const resource = useEvaluation()

  if (!resource || resource.isLoading) return <LoadingState />
  if (resource.error) return <ErrorState error={resource.error} onRetry={resource.reload} />
  if (!resource.data) return null

  const {
    grant,
    can_submit: canSubmit,
    feedback_until: feedbackUntil,
    versions,
    access_enforced: enforced,
  } = resource.data
  const latest = resource.data.feedback

  return (
    <>
      <PageHeader
        title="Avaliar o N1Rota"
        subtitle="Programa de Avaliação: sua opinião orienta as próximas melhorias"
      />

      {grant === null ? (
        <Card title="Programa de Avaliação" titleId="evaluation-none-title">
          <p className={styles.text}>
            Esta área é para participantes do Programa de Avaliação do N1Rota. Para participar, fale
            com a equipe Nissitech informando o e-mail usado no cadastro.
          </p>
          <a className={styles.link} href={SUPPORT_WHATSAPP_URL} target="_blank" rel="noreferrer">
            Falar com a equipe
          </a>
        </Card>
      ) : (
        <div className={styles.stack}>
          <Card title="Seu acesso de avaliação" titleId="evaluation-status-title">
            {grant.status === 'active' && !enforced ? (
              <p className={styles.text}>
                Participação no Programa de Avaliação até{' '}
                <strong>{formatDateTime(grant.ends_at)}</strong> ({grant.days_remaining}{' '}
                {grant.days_remaining === 1 ? 'dia restante' : 'dias restantes'}). Sem cobrança.
              </p>
            ) : !enforced ? (
              <p className={styles.text}>
                Sua participação no Programa de Avaliação{' '}
                {grant.status === 'revoked' ? 'foi encerrada' : 'terminou'} em{' '}
                <strong>{formatDateTime(grant.ended_at ?? grant.ends_at)}</strong>.
              </p>
            ) : grant.status === 'active' ? (
              <p className={styles.text}>
                Acesso completo, sem cobrança, até <strong>{formatDateTime(grant.ends_at)}</strong>{' '}
                ({grant.days_remaining}{' '}
                {grant.days_remaining === 1 ? 'dia restante' : 'dias restantes'}). O período não se
                renova nem vira assinatura automaticamente.
              </p>
            ) : (
              <>
                <p className={styles.text}>
                  Seu período de avaliação{' '}
                  {grant.status === 'revoked' ? 'foi encerrado' : 'terminou'} em{' '}
                  <strong>{formatDateTime(grant.ended_at ?? grant.ends_at)}</strong>. Seus dados
                  continuam guardados e você pode consultá-los e exportá-los.
                </p>
                <p className={styles.text}>
                  Para continuar registrando, veja <Link to="/assinatura">Assinatura</Link>.
                </p>
              </>
            )}
          </Card>

          <Card title="Sua avaliação" titleId="evaluation-form-title">
            {versions > 0 && latest?.created_at && (
              <p className={styles.muted}>
                Última versão enviada em {formatDateTime(latest.created_at)}. Enviar de novo cria
                uma nova versão; as anteriores ficam guardadas.
              </p>
            )}
            {canSubmit ? (
              <>
                {grant.status !== 'active' && feedbackUntil && (
                  <Alert tone="info">
                    Você ainda pode enviar sua avaliação final até {formatDateTime(feedbackUntil)}.
                  </Alert>
                )}
                {/* Recriado a cada versão enviada: começa preenchido com a última. */}
                <FeedbackForm
                  key={latest?.version ?? 0}
                  initial={initialForm(latest)}
                  answered={latest !== null}
                  hasVersions={versions > 0}
                  onSaved={resource.reload}
                />
              </>
            ) : (
              <Alert tone="info">
                {feedbackUntil
                  ? `O prazo para enviar avaliações terminou em ${formatDateTime(feedbackUntil)}.`
                  : 'O envio de avaliações não está disponível.'}
              </Alert>
            )}
          </Card>
        </div>
      )}
    </>
  )
}

interface FeedbackFormProps {
  initial: FeedbackInput
  answered: boolean
  hasVersions: boolean
  onSaved(): void
}

function FeedbackForm({ initial, answered, hasVersions, onSaved }: FeedbackFormProps) {
  const toast = useToast()
  const [form, setForm] = useState<FeedbackInput>(initial)
  const [answeredFeatures, setAnsweredFeatures] = useState(answered)
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await submitFeedback(form)
      toast.notify('Avaliação registrada. Obrigado!', 'success')
      onSaved()
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  const fieldError = (name: string) => (error?.isValidation ? error.fieldError(name) : undefined)
  const ready = form.overall > 0 && form.ease > 0 && answeredFeatures

  return (
    <form className={styles.form} onSubmit={handleSubmit} noValidate>
      {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
      <StarRating
        legend="Avaliação geral"
        name="overall"
        value={form.overall}
        onChange={(overall) => setForm({ ...form, overall })}
        error={fieldError('overall')}
      />
      <StarRating
        legend="Facilidade de utilização"
        name="ease"
        value={form.ease}
        onChange={(ease) => setForm({ ...form, ease })}
        error={fieldError('ease')}
      />
      <ChoiceCards
        legend="As funcionalidades atenderam às suas necessidades?"
        name="features"
        choices={FEATURE_CHOICES}
        value={form.features}
        onChange={(features) => {
          setAnsweredFeatures(true)
          setForm({ ...form, features })
        }}
        error={fieldError('features')}
      />
      {TEXT_FIELDS.map(([name, label, placeholder]) => (
        <label key={name} className={styles.field}>
          <span className={styles.legend}>{label}</span>
          <textarea
            name={name}
            className={styles.textarea}
            maxLength={TEXT_MAX}
            placeholder={placeholder}
            value={form[name]}
            onChange={(event) => setForm({ ...form, [name]: event.target.value })}
          />
          {fieldError(name) && <span className={styles.error}>{fieldError(name)}</span>}
        </label>
      ))}
      <p className={styles.muted}>
        Sua avaliação é vista apenas pela equipe Nissitech e não é publicada sem a sua autorização.
      </p>
      <Button type="submit" loading={submitting} disabled={!ready}>
        {hasVersions ? 'Enviar nova versão' : 'Enviar avaliação'}
      </Button>
    </form>
  )
}
