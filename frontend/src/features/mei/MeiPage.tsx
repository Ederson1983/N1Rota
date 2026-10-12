import { useCallback, useState, type FormEvent } from 'react'
import listStyles from '../../components/data/RecordList.module.css'
import formStyles from '../../components/forms/SectionedForm.module.css'
import { PageHeader } from '../../components/layout/PageHeader'
import layout from '../../components/layout/RecordPage.module.css'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { TextField } from '../../components/ui/Field'
import { Kpi } from '../../components/ui/Kpi'
import { ProgressBar } from '../../components/ui/ProgressBar'
import { StatusBadge } from '../../components/ui/StatusBadge'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { MeiOverview, MeiRecord } from '../../lib/api/contracts'
import { toDecimalInput } from '../../lib/decimalInput'
import { capitalize, formatCurrency, formatMonth } from '../../lib/format'
import { optionalDecimal, requiredDecimal } from '../../lib/formValues'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useFormSubmit, type FieldErrors } from '../../lib/hooks/useFormSubmit'
import { useAuthenticatedSession } from '../session/SessionContext'
import { deleteMeiRecord, fetchMei, saveMeiLimit, saveMeiRecord } from './meiApi'
import styles from './MeiPage.module.css'

const MONTH_LENGTH = 7

/** MEI & impostos (M11): faturamento por competência, DAS e limite anual. */
export function MeiPage() {
  const { tenant } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentYear = Number(tenant.today.slice(0, 4))
  const [year, setYear] = useState(currentYear)
  const [refreshToken, setRefreshToken] = useState(0)
  const [editing, setEditing] = useState<MeiRecord | null>(null)
  const loader = useCallback((signal: AbortSignal) => fetchMei(year, signal), [year])
  const resource = useApiResource(loader, refreshToken)
  const refresh = () => setRefreshToken((token) => token + 1)

  async function remove(month: string) {
    try {
      await deleteMeiRecord(month)
      notify('Lançamento removido.')
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível remover.', 'error')
    }
  }

  return (
    <>
      <PageHeader
        title="MEI & impostos"
        subtitle="Faturamento, DAS e acompanhamento do limite anual"
        actions={
          <div className={styles.yearNav} role="group" aria-label="Ano">
            <Button
              variant="ghost"
              icon="chevronLeft"
              aria-label="Ano anterior"
              onClick={() => setYear(year - 1)}
            />
            <span className={styles.year}>{year}</span>
            <Button
              variant="ghost"
              icon="chevronRight"
              aria-label="Próximo ano"
              disabled={year >= currentYear}
              onClick={() => setYear(year + 1)}
            />
          </div>
        }
      />
      {resource.isLoading ? (
        <LoadingState label="Carregando MEI…" />
      ) : resource.error || resource.data === null ? (
        <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
      ) : (
        <div className={layout.layout}>
          <div className={layout.formColumn}>
            <div className={styles.stack}>
              <Card
                title={editing ? `Editar ${capitalize(formatMonth(editing.month))}` : 'Lançar mês'}
                titleId="mei-form-title"
              >
                <RecordForm
                  key={`${editing?.month ?? 'new'}-${refreshToken}`}
                  defaultMonth={tenant.today.slice(0, MONTH_LENGTH)}
                  today={tenant.today}
                  editing={editing}
                  onCancel={editing ? () => setEditing(null) : undefined}
                  onSave={async (month, input) => {
                    await saveMeiRecord(month, input)
                    notify('Lançamento salvo!')
                    setEditing(null)
                    refresh()
                  }}
                />
              </Card>
              <Card title="Limite anual do MEI" titleId="mei-limit-title">
                <LimitForm
                  key={`${resource.data.annual_limit}-${refreshToken}`}
                  limit={resource.data.annual_limit}
                  onSave={async (limit) => {
                    await saveMeiLimit(limit)
                    notify('Limite salvo!')
                    refresh()
                  }}
                />
              </Card>
            </div>
          </div>
          <div className={layout.historyColumn}>
            <LimitStatus overview={resource.data} />
            <Card title={`Histórico ${year}`} titleId="mei-history-title">
              {resource.data.records.length === 0 ? (
                <EmptyState
                  icon="tax"
                  title="Nenhum lançamento neste ano"
                  description="Lance o faturamento e o DAS de cada mês."
                />
              ) : (
                <ul className={listStyles.list}>
                  {resource.data.records.map((record) => (
                    <li key={record.month} className={listStyles.item}>
                      <div className={listStyles.main}>
                        <div>
                          <p className={listStyles.date}>{capitalize(formatMonth(record.month))}</p>
                          <p className={listStyles.meta}>
                            DAS {formatCurrency(record.das_amount ?? '0')} · retenção{' '}
                            {formatCurrency(record.platform_withholding ?? '0')}
                            {Number(record.das_amount) > 0 && (
                              <StatusBadge
                                status={record.das_paid_at ? 'paid' : 'pending'}
                                label={record.das_paid_at ? 'DAS pago' : 'DAS pendente'}
                              />
                            )}
                          </p>
                        </div>
                        <div className={styles.amounts}>
                          <p className={`${listStyles.total} tabular`}>
                            {formatCurrency(record.gross_revenue)}
                          </p>
                          <p className={listStyles.meta}>líquido {formatCurrency(record.net)}</p>
                        </div>
                      </div>
                      <div className={listStyles.actions}>
                        <Button variant="subtle" icon="edit" onClick={() => setEditing(record)}>
                          Editar<span className="visually-hidden"> {record.month}</span>
                        </Button>
                        <Button
                          variant="subtle"
                          icon="trash"
                          onClick={() => void remove(record.month)}
                        >
                          Remover<span className="visually-hidden"> {record.month}</span>
                        </Button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </div>
        </div>
      )}
    </>
  )
}

function LimitStatus({ overview }: { overview: MeiOverview }) {
  const { summary } = overview

  return (
    <>
      <div className={styles.kpis}>
        <Kpi
          label="Faturado no ano"
          value={formatCurrency(summary.gross_revenue_total)}
          tone="green"
        />
        <Kpi
          label="DAS no ano"
          value={formatCurrency(summary.das_total)}
          detail={`${summary.das_pending_count} pendente(s)`}
          tone={summary.das_pending_count > 0 ? 'amber' : 'neutral'}
        />
      </div>
      {overview.annual_limit === null ? (
        <Alert tone="info">
          Informe o limite anual do MEI vigente (confira no Portal do Empreendedor) para acompanhar
          quanto ainda pode faturar.
        </Alert>
      ) : (
        <Card title="Uso do limite anual" titleId="mei-usage-title">
          <div className={styles.usage}>
            <span className="tabular">
              {formatCurrency(summary.gross_revenue_total)} de{' '}
              {formatCurrency(overview.annual_limit)}
            </span>
            <strong>{summary.limit_used_percent}%</strong>
          </div>
          <ProgressBar
            percent={summary.limit_used_percent ?? 0}
            tone={
              summary.alert === 'critical' ? 'red' : summary.alert === 'warning' ? 'amber' : 'green'
            }
            label="Uso do limite anual do MEI"
          />
          <p className={styles.remaining}>
            Restam {formatCurrency(summary.limit_remaining ?? '0')}
          </p>
          {summary.alert === 'critical' && (
            <Alert tone="danger">
              Próximo do limite do MEI! Avalie a migração para ME com seu contador.
            </Alert>
          )}
          {summary.alert === 'warning' && (
            <Alert tone="warning">Você já usou mais de 75% do limite anual.</Alert>
          )}
        </Card>
      )}
    </>
  )
}

const RECORD_FIELDS = [
  'gross_revenue',
  'das_amount',
  'das_paid_at',
  'platform_withholding',
] as const

function RecordForm({
  defaultMonth,
  today,
  editing,
  onSave,
  onCancel,
}: {
  defaultMonth: string
  today: string
  editing: MeiRecord | null
  onSave(
    month: string,
    input: {
      gross_revenue: string
      das_amount: string | null
      das_paid_at: string | null
      platform_withholding: string | null
    },
  ): Promise<void>
  onCancel?: () => void
}) {
  const [month, setMonth] = useState(editing?.month ?? defaultMonth)
  const [revenue, setRevenue] = useState(toDecimalInput(editing?.gross_revenue))
  const [das, setDas] = useState(toDecimalInput(editing?.das_amount))
  const [paidAt, setPaidAt] = useState(editing?.das_paid_at ?? '')
  const [withholding, setWithholding] = useState(toDecimalInput(editing?.platform_withholding))
  const { errors, formError, submitting, submit } = useFormSubmit(RECORD_FIELDS)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<(typeof RECORD_FIELDS)[number]> = {}
    const revenueValue = requiredDecimal(revenue === '' ? '0' : revenue)
    const dasValue = optionalDecimal(das)
    const withholdingValue = optionalDecimal(withholding)
    if (revenueValue === undefined) local.gross_revenue = 'Valor inválido.'
    if (dasValue === undefined) local.das_amount = 'Valor inválido.'
    if (withholdingValue === undefined) local.platform_withholding = 'Valor inválido.'

    await submit(local, () =>
      onSave(month, {
        gross_revenue: revenueValue ?? '0',
        das_amount: dasValue ?? null,
        das_paid_at: paidAt || null,
        platform_withholding: withholdingValue ?? null,
      }),
    )
  }

  return (
    <form
      className={formStyles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Lançamento MEI"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      <div className={formStyles.grid}>
        <TextField
          label="Mês"
          type="month"
          max={defaultMonth}
          disabled={editing !== null}
          value={month}
          onChange={(event) => setMonth(event.target.value)}
        />
        <TextField
          label="Faturamento bruto"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          value={revenue}
          onChange={(event) => setRevenue(event.target.value)}
          error={errors.gross_revenue}
        />
        <TextField
          label="Valor do DAS"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          hint="Usado pela Régua do Dia neste mês."
          value={das}
          onChange={(event) => setDas(event.target.value)}
          error={errors.das_amount}
        />
        <TextField
          label="DAS pago em"
          type="date"
          max={today}
          value={paidAt}
          onChange={(event) => setPaidAt(event.target.value)}
          error={errors.das_paid_at}
        />
        <TextField
          label="Retenção das plataformas"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          value={withholding}
          onChange={(event) => setWithholding(event.target.value)}
          error={errors.platform_withholding}
        />
      </div>
      <div className={formStyles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          Salvar lançamento
        </Button>
      </div>
    </form>
  )
}

function LimitForm({
  limit,
  onSave,
}: {
  limit: string | null
  onSave(limit: string | null): Promise<void>
}) {
  const [value, setValue] = useState(toDecimalInput(limit))
  const { errors, formError, submitting, submit } = useFormSubmit(['annual_limit'] as const)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const parsed = optionalDecimal(value)
    await submit(parsed === undefined ? { annual_limit: 'Valor inválido.' } : {}, () =>
      onSave(parsed ?? null),
    )
  }

  return (
    <form
      className={formStyles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Limite anual do MEI"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      <TextField
        label="Limite anual vigente"
        prefix="R$"
        inputMode="decimal"
        placeholder="Informe o valor oficial"
        hint="O N1Rota não fixa o limite: confira o valor vigente no Portal do Empreendedor (o Rota Livre usava 81.000)."
        value={value}
        onChange={(event) => setValue(event.target.value)}
        error={errors.annual_limit}
      />
      <div className={formStyles.actions}>
        <Button type="submit" variant="ghost" icon="check" loading={submitting}>
          Salvar limite
        </Button>
      </div>
    </form>
  )
}
