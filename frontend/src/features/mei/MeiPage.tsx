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
import type { MeiLimitStatus, MeiOverview, MeiRecord } from '../../lib/api/contracts'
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
              <Card title={`Limite anual de ${year}`} titleId="mei-limit-title">
                <LimitForm
                  key={`${year}-${resource.data.annual_limit ?? 'none'}`}
                  year={year}
                  limit={resource.data.annual_limit}
                  legacy={resource.data.annual_limit_source === 'legacy'}
                  onSave={async (limit) => {
                    await saveMeiLimit(year, limit)
                    notify('Limite salvo!')
                    refresh()
                  }}
                />
              </Card>
              <MeiHelp />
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

/** Texto, cor e tom de cada faixa (as faixas vêm do servidor, em reais exatos). */
const LIMIT_PRESENTATION: Record<
  Exclude<MeiLimitStatus, 'not_configured'>,
  {
    tone: 'green' | 'amber' | 'red'
    alert: 'info' | 'warning' | 'danger' | null
    title?: string
    text?: string
  }
> = {
  normal: { tone: 'green', alert: null },
  attention: {
    tone: 'amber',
    alert: 'warning',
    title: 'Atenção ao limite',
    text: 'O faturamento lançado já passou de 75% do limite anual que você informou.',
  },
  critical: {
    tone: 'red',
    alert: 'danger',
    title: 'Perto do limite',
    text: 'O faturamento lançado já passou de 90% do limite anual que você informou. Acompanhe os próximos meses com atenção.',
  },
  reached: {
    tone: 'red',
    alert: 'danger',
    title: 'Limite atingido',
    text: 'O faturamento lançado chegou exatamente ao limite anual que você informou.',
  },
  exceeded: {
    tone: 'red',
    alert: 'danger',
    title: 'Limite ultrapassado',
    text: 'O faturamento lançado passou do limite anual que você informou.',
  },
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
          detail={
            summary.das_pending_count === 0
              ? 'nenhum pendente'
              : summary.das_pending_count === 1
                ? '1 pendente'
                : `${summary.das_pending_count} pendentes`
          }
          tone={summary.das_pending_count > 0 ? 'amber' : 'neutral'}
        />
      </div>
      {overview.annual_limit === null || summary.limit_status === 'not_configured' ? (
        <Alert tone="info" title={`Limite de ${overview.year} não informado`}>
          Informe o limite anual do MEI que vale para {overview.year} (confira o valor em fontes
          oficiais, como o Portal do Empreendedor) para acompanhar quanto ainda pode faturar.
        </Alert>
      ) : (
        <LimitUsage overview={overview} limit={overview.annual_limit} />
      )}
    </>
  )
}

function LimitUsage({ overview, limit }: { overview: MeiOverview; limit: string }) {
  const { summary } = overview
  const status = summary.limit_status as Exclude<MeiLimitStatus, 'not_configured'>
  const presentation = LIMIT_PRESENTATION[status]
  const over = status === 'exceeded'

  return (
    <Card title={`Uso do limite anual de ${overview.year}`} titleId="mei-usage-title">
      <div className={styles.usage}>
        <span className="tabular">
          {formatCurrency(summary.gross_revenue_total)} de {formatCurrency(limit)}
        </span>
        <strong className="tabular">{formatPercent(summary.limit_used_percent)}</strong>
      </div>
      <ProgressBar
        percent={Math.min(100, Number(summary.limit_used_percent ?? 0))}
        tone={presentation.tone}
        label={`Uso do limite anual do MEI de ${overview.year}`}
      />
      {over ? (
        <dl className={styles.excess}>
          <div>
            <dt>Limite informado</dt>
            <dd className="tabular">{formatCurrency(limit)}</dd>
          </div>
          <div>
            <dt>Faturamento lançado</dt>
            <dd className="tabular">{formatCurrency(summary.gross_revenue_total)}</dd>
          </div>
          <div>
            <dt>Valor acima do limite</dt>
            <dd className="tabular">{formatCurrency(summary.limit_excess ?? '0')}</dd>
          </div>
        </dl>
      ) : (
        <p className={styles.remaining}>
          {status === 'reached'
            ? 'Não resta margem até o limite informado.'
            : `Restam ${formatCurrency(summary.limit_remaining ?? '0')} até o limite informado.`}
        </p>
      )}
      {presentation.alert && (
        <Alert tone={presentation.alert} title={presentation.title}>
          {presentation.text}{' '}
          {(status === 'reached' || over) &&
            'Verifique as consequências com um contador ou em fontes oficiais. O N1Rota acompanha os valores que você lança; não faz apuração fiscal.'}
        </Alert>
      )}
    </Card>
  )
}

const PERCENT_FORMATTER = new Intl.NumberFormat('pt-BR', {
  minimumFractionDigits: 0,
  maximumFractionDigits: 2,
})

function formatPercent(value: string | null): string {
  return value === null ? '—' : `${PERCENT_FORMATTER.format(Number(value))}%`
}

/** Explicações curtas para quem não conhece o MEI (sem orientação fiscal). */
function MeiHelp() {
  return (
    <Card title="Entenda os termos" titleId="mei-help-title">
      <dl className={styles.help}>
        <div>
          <dt>Faturamento bruto</dt>
          <dd>Tudo o que entrou no mês pelo seu trabalho, antes de descontar custos.</dd>
        </div>
        <div>
          <dt>DAS</dt>
          <dd>A guia mensal do MEI, que reúne os tributos. O valor é o da guia que você paga.</dd>
        </div>
        <div>
          <dt>Retenção das plataformas</dt>
          <dd>Valores que a plataforma já reteve antes de repassar a você, quando houver.</dd>
        </div>
        <div>
          <dt>Limite anual informado</dt>
          <dd>
            O teto de faturamento do MEI para o ano, que você informa conferindo em fontes oficiais.
            O N1Rota não define esse valor.
          </dd>
        </div>
        <div>
          <dt>Controle, não apuração</dt>
          <dd>
            O N1Rota organiza os valores que você lança. Ele não emite guias, não envia declarações
            e não substitui o contador nem os canais oficiais.
          </dd>
        </div>
      </dl>
    </Card>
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
          hint="Tudo o que entrou no mês, antes dos custos."
          value={revenue}
          onChange={(event) => setRevenue(event.target.value)}
          error={errors.gross_revenue}
        />
        <TextField
          label="Valor do DAS"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          hint="Valor da guia do mês. Entra na Meta do Dia deste mês."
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
          hint="O que a plataforma já reteve, se houver."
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
  year,
  limit,
  legacy,
  onSave,
}: {
  year: number
  limit: string | null
  legacy: boolean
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
      {legacy && (
        <Alert tone="info">
          Este valor foi copiado do limite que você informou antes, quando ele valia para todos os
          anos. Confira se é o limite de {year} e salve para confirmar.
        </Alert>
      )}
      <TextField
        label={`Limite anual de ${year}`}
        prefix="R$"
        inputMode="decimal"
        placeholder="Informe o valor oficial"
        hint="Vale só para este ano. O N1Rota não fixa o limite: confira o valor em fontes oficiais."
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
