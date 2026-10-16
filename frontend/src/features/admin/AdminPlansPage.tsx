import { useCallback, useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { Checkbox } from '../../components/ui/Checkbox'
import { SelectField, TextField } from '../../components/ui/Field'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { formatCurrency } from '../../lib/format'
import {
  changePlanStatus,
  createPlan,
  fetchPlans,
  updatePlan,
  type AdminPlan,
} from './commercialApi'
import { useAdminResource } from './adminHooks'
import { useAdminSession } from './AdminSessionContext'
import { INTERVAL_LABELS, PLAN_STATUS_LABELS, formatDate } from './labels'
import styles from './AdminPages.module.css'

/**
 * Planos comerciais. O sistema não define preços: quem publica informa e
 * confirma o valor. Preço só muda em rascunho; para outro preço, novo plano.
 */
export function AdminPlansPage() {
  const { admin } = useAdminSession()
  const [refresh, setRefresh] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchPlans(signal), [])
  const resource = useAdminResource(loader, refresh)
  const canManage = admin?.permissions.includes('manage_plans') ?? false
  const reload = () => setRefresh((value) => value + 1)

  return (
    <>
      <PageHeader
        title="Planos"
        subtitle="Catálogo de planos, preços e assinaturas em cada plano"
      />
      <div className={styles.stack}>
        <Alert tone="info">
          Assinaturas guardam o preço contratado: mudar o catálogo nunca altera o que já foi
          vendido. Um plano com assinaturas não muda de preço — crie um novo plano.
        </Alert>
        {resource.isLoading && <LoadingState />}
        {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
        {resource.data && resource.data.data.length === 0 && (
          <EmptyState
            icon="card"
            title="Nenhum plano cadastrado"
            description="O preço oficial do N1Rota ainda não foi definido."
          />
        )}
        {resource.data &&
          resource.data.data.map((plan) => (
            <PlanCard key={plan.id} plan={plan} canManage={canManage} onChanged={reload} />
          ))}
        {canManage && resource.data && (
          <NewPlanForm testAllowed={resource.data.meta.test_plans_allowed} onCreated={reload} />
        )}
        {!canManage && (
          <p className={styles.muted}>Somente o proprietário do painel cria e publica planos.</p>
        )}
      </div>
    </>
  )
}

function PlanCard({
  plan,
  canManage,
  onChanged,
}: {
  plan: AdminPlan
  canManage: boolean
  onChanged(): void
}) {
  const { notify } = useToast()
  const [editing, setEditing] = useState(false)
  const [name, setName] = useState(plan.name)
  const [description, setDescription] = useState(plan.description ?? '')
  const [price, setPrice] = useState(plan.price_amount)
  const [confirmPrice, setConfirmPrice] = useState('')
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<ApiError | null>(null)

  async function run(name: string, action: () => Promise<unknown>, message: string) {
    setBusy(name)
    setError(null)
    try {
      await action()
      notify(message)
      setEditing(false)
      setConfirmPrice('')
      onChanged()
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setBusy(null)
    }
  }

  function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    void run(
      'save',
      () => updatePlan(plan.id, { name, description, price_amount: price }),
      'Plano atualizado.',
    )
  }

  return (
    <Card
      title={`${plan.name} · ${formatCurrency(plan.price_amount)} ${INTERVAL_LABELS[plan.billing_interval]}`}
      titleId={`plan-${plan.id}`}
      actions={
        <span
          className={`${styles.pill} ${plan.status === 'active' ? styles.pillOk : plan.status === 'draft' ? styles.pillWarn : ''}`}
        >
          {PLAN_STATUS_LABELS[plan.status]}
          {plan.is_test && ' · teste'}
        </span>
      }
    >
      <dl className={styles.facts}>
        <div>
          <dt>Código</dt>
          <dd className={styles.mono}>{plan.code}</dd>
        </div>
        <div>
          <dt>Assinaturas</dt>
          <dd>
            {plan.subscriptions?.paying ?? 0} pagante(s) · {plan.subscriptions?.open ?? 0} em aberto
            · {plan.subscriptions?.total ?? 0} no total
          </dd>
        </div>
        <div>
          <dt>Descrição</dt>
          <dd>{plan.description ?? '—'}</dd>
        </div>
        <div>
          <dt>Criado em</dt>
          <dd>{formatDate(plan.created_at)}</dd>
        </div>
        <div>
          <dt>Histórico de preços</dt>
          <dd>
            {(plan.price_history ?? []).length === 0
              ? '—'
              : (plan.price_history ?? []).map((entry) => (
                  <span key={entry.valid_from} className={styles.historyLine}>
                    {formatCurrency(entry.price_amount)} desde {formatDate(entry.valid_from)}
                    {entry.valid_to ? ` até ${formatDate(entry.valid_to)}` : ' (vigente)'}
                  </span>
                ))}
          </dd>
        </div>
      </dl>

      {error && <Alert tone="danger">{error.message}</Alert>}

      {canManage && editing && (
        <form className={styles.statusForm} onSubmit={save} noValidate>
          <div className={styles.formGrid}>
            <TextField
              label="Nome"
              value={name}
              error={error?.fieldError('name')}
              onChange={(event) => setName(event.target.value)}
            />
            <TextField
              label="Preço (R$)"
              inputMode="decimal"
              value={price}
              disabled={plan.status !== 'draft'}
              hint={plan.status !== 'draft' ? 'Publicado: o preço não muda.' : undefined}
              error={error?.fieldError('price_amount')}
              onChange={(event) => setPrice(event.target.value.replace(',', '.'))}
            />
          </div>
          <TextField
            label="Descrição"
            value={description}
            onChange={(event) => setDescription(event.target.value)}
          />
          <div className={styles.actionsRow}>
            <Button type="submit" loading={busy === 'save'}>
              Salvar
            </Button>
            <Button type="button" variant="subtle" onClick={() => setEditing(false)}>
              Cancelar
            </Button>
          </div>
        </form>
      )}

      {canManage && !editing && (
        <div className={styles.actionsRow}>
          {plan.status !== 'retired' && (
            <Button variant="ghost" icon="edit" onClick={() => setEditing(true)}>
              Editar
            </Button>
          )}
          {plan.status === 'draft' && (
            <>
              <TextField
                label={`Para publicar, digite o preço (${plan.price_amount.replace('.', ',')})`}
                inputMode="decimal"
                value={confirmPrice}
                error={error?.fieldError('confirm_price')}
                onChange={(event) => setConfirmPrice(event.target.value)}
              />
              <Button
                variant="success"
                loading={busy === 'publish'}
                disabled={confirmPrice === ''}
                onClick={() =>
                  void run(
                    'publish',
                    () => changePlanStatus(plan.id, 'active', confirmPrice),
                    'Plano publicado.',
                  )
                }
              >
                Publicar
              </Button>
            </>
          )}
          {plan.status === 'active' && (
            <Button
              variant="subtle"
              loading={busy === 'retire'}
              onClick={() =>
                void run(
                  'retire',
                  () => changePlanStatus(plan.id, 'retired'),
                  'Plano retirado do catálogo.',
                )
              }
            >
              Retirar do catálogo
            </Button>
          )}
          {plan.status === 'retired' && (
            <p className={styles.muted}>
              Retirado: assinaturas existentes continuam com as condições contratadas.
            </p>
          )}
        </div>
      )}
    </Card>
  )
}

function NewPlanForm({ testAllowed, onCreated }: { testAllowed: boolean; onCreated(): void }) {
  const { notify } = useToast()
  const [form, setForm] = useState({
    code: '',
    name: '',
    description: '',
    price_amount: '',
    billing_interval: 'month' as 'month' | 'year',
    is_test: false,
  })
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await createPlan(form)
      notify('Plano criado como rascunho.')
      setForm({
        code: '',
        name: '',
        description: '',
        price_amount: '',
        billing_interval: 'month',
        is_test: false,
      })
      onCreated()
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="Novo plano" titleId="new-plan-title">
      <form className={styles.statusForm} onSubmit={submit} noValidate>
        <div className={styles.formGrid}>
          <TextField
            label="Nome"
            value={form.name}
            error={error?.fieldError('name')}
            onChange={(event) => setForm({ ...form, name: event.target.value })}
          />
          <TextField
            label="Código (letras minúsculas, números e hífen)"
            value={form.code}
            error={error?.fieldError('code')}
            onChange={(event) => setForm({ ...form, code: event.target.value.toLowerCase() })}
          />
          <TextField
            label="Preço (R$)"
            inputMode="decimal"
            value={form.price_amount}
            error={error?.fieldError('price_amount')}
            onChange={(event) =>
              setForm({ ...form, price_amount: event.target.value.replace(',', '.') })
            }
          />
          <SelectField
            label="Periodicidade"
            options={[
              { value: 'month', label: 'Mensal' },
              { value: 'year', label: 'Anual' },
            ]}
            value={form.billing_interval}
            onChange={(value) => setForm({ ...form, billing_interval: value as 'month' | 'year' })}
          />
        </div>
        <TextField
          label="Descrição"
          value={form.description}
          onChange={(event) => setForm({ ...form, description: event.target.value })}
        />
        {testAllowed && (
          <Checkbox
            label="Plano de teste (só existe em desenvolvimento)"
            checked={form.is_test}
            onChange={(checked) => setForm({ ...form, is_test: checked })}
          />
        )}
        {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
        <Button type="submit" loading={saving}>
          Criar rascunho
        </Button>
      </form>
    </Card>
  )
}
