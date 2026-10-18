import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { Icon } from '../../components/icons/Icon'
import { ProgressBar } from '../../components/ui/ProgressBar'
import type {
  CommitmentSource,
  DailyTarget,
  DailyTargetResult,
  FinancialSettings,
} from '../../lib/api/contracts'
import { formatCurrency } from '../../lib/format'
import { STATUS_PRESENTATION } from './statusPresentation'
import styles from './DailyTargetView.module.css'

interface DailyTargetViewProps {
  result: DailyTargetResult
  settings: FinancialSettings
  sources?: DailyTarget['sources']
}

/** Apresentação da Meta do Dia; todos os valores vêm calculados do servidor. */
export function DailyTargetView({ result, settings, sources = null }: DailyTargetViewProps) {
  return (
    <div className={styles.view}>
      <TodayCard result={result} />
      <div className={styles.columns}>
        <NeedCard result={result} settings={settings} sources={sources} />
        <MonthCard result={result} />
      </div>
      <HowItWorks result={result} settings={settings} />
    </div>
  )
}

function TodayCard({ result }: { result: DailyTargetResult }) {
  const status = STATUS_PRESENTATION[result.status]
  const hasDailyTarget = result.adjusted_daily_target !== null

  return (
    <section className={`${styles.today} ${styles[status.tone]}`} aria-labelledby="today-title">
      <div className={styles.todayHeader}>
        <h2 id="today-title" className={styles.cardLabel}>
          {hasDailyTarget ? 'Meta de hoje' : 'Situação do mês'}
        </h2>
        <span className={styles.status}>
          <Icon name={status.icon} size={16} />
          {status.label}
        </span>
      </div>

      {hasDailyTarget ? (
        <>
          <p className={`${styles.hero} tabular`}>
            {formatCurrency(result.adjusted_daily_target ?? '0')}
          </p>
          <ProgressBar
            percent={result.today_progress_percent ?? 0}
            tone={status.tone}
            size="lg"
            label="Quanto da meta de hoje você já recebeu"
          />
          <dl className={styles.todayStats}>
            <Stat
              label="Você já recebeu"
              value={formatCurrency(result.received_today)}
              tone="green"
            />
            <Stat
              label="Ainda falta"
              value={formatCurrency(result.remaining_today ?? '0')}
              tone="amber"
            />
            <Stat label="Progresso" value={`${result.today_progress_percent ?? 0}%`} />
          </dl>
        </>
      ) : (
        <ClosedState result={result} />
      )}
    </section>
  )
}

function ClosedState({ result }: { result: DailyTargetResult }) {
  if (result.status === 'goal_reached') {
    return (
      <p className={styles.closedText}>
        Você já recebeu {formatCurrency(result.received_month)} e cobriu a necessidade de{' '}
        {formatCurrency(result.monthly_need)} deste mês.
      </p>
    )
  }

  if (result.status === 'no_days_left') {
    return (
      <p className={styles.closedText}>
        Faltam <strong>{formatCurrency(result.remaining_month)}</strong> para fechar o mês, mas os{' '}
        {result.planned_workdays} dias planejados já foram trabalhados. Revise os dias de trabalho
        para recalcular a meta.
      </p>
    )
  }

  return (
    <p className={styles.closedText}>
      Recebido no mês: <strong>{formatCurrency(result.received_month)}</strong> de{' '}
      {formatCurrency(result.monthly_need)}
      {result.remaining_month !== '0.00' && (
        <> — faltaram {formatCurrency(result.remaining_month)}</>
      )}
      .
    </p>
  )
}

function NeedCard({ result, settings, sources = null }: DailyTargetViewProps) {
  const source = (key: keyof NonNullable<DailyTarget['sources']>) => sources?.[key]
  const { components } = result

  return (
    <Card title="Necessidade do mês" titleId="need-title">
      <dl className={styles.lines}>
        <Line label="Renda desejada" value={components.desired_income} />
        {components.personal_expenses !== null && (
          <Line
            label="Despesas pessoais"
            value={components.personal_expenses}
            source={source('personal_expenses')}
          />
        )}
        <Line
          label="Parcelas de dívidas"
          value={components.debt_installments}
          source={source('debt_installments')}
        />
        <Line
          label="Custos do veículo"
          value={components.operating_costs}
          source={source('operating_costs')}
        />
        <Line label="Tributos (DAS)" value={components.taxes} source={source('taxes')} />
        <Line
          label={`Reserva (${formatPercent(settings.reserve_percentage)} da renda)`}
          value={components.reserve}
        />
      </dl>
      <div className={styles.total}>
        <span>Total necessário (líquido)</span>
        <strong className="tabular">{formatCurrency(result.monthly_need)}</strong>
      </div>
      {result.monthly_gross_equivalent !== null && (
        <div className={styles.gross}>
          <span>
            Faturamento bruto equivalente
            <small> com taxa de {formatPercent(settings.platform_rate)}</small>
          </span>
          <strong className="tabular">{formatCurrency(result.monthly_gross_equivalent)}</strong>
        </div>
      )}
    </Card>
  )
}

function MonthCard({ result }: { result: DailyTargetResult }) {
  return (
    <Card title="Andamento do mês" titleId="month-progress-title">
      <dl className={styles.grid}>
        <Stat
          label="Meta diária base"
          value={formatCurrency(result.base_daily_target)}
          tone="amber"
        />
        {result.base_daily_target_gross !== null && (
          <Stat
            label="Equivalente bruto/dia"
            value={formatCurrency(result.base_daily_target_gross)}
          />
        )}
        <Stat label="Recebido no mês" value={formatCurrency(result.received_month)} tone="green" />
        <Stat label="Falta no mês" value={formatCurrency(result.remaining_month)} tone="red" />
        <Stat
          label="Trabalhados até ontem"
          value={`${result.worked_days_before_today} de ${result.planned_workdays}`}
        />
        <Stat label="Dias restantes (com hoje)" value={String(result.remaining_planned_days)} />
      </dl>
      {result.gross_converted_month !== '0.00' && (
        <Alert tone="info">
          {formatCurrency(result.gross_converted_month)} do recebido vieram de lançamentos brutos,
          convertidos pela taxa da plataforma.
        </Alert>
      )}
    </Card>
  )
}

function HowItWorks({ result, settings }: DailyTargetViewProps) {
  return (
    <details className={styles.how}>
      <summary className={styles.howSummary}>Como a Meta do Dia é calculada</summary>
      <ol className={styles.howList}>
        <li>
          Somamos o que você precisa no mês: renda desejada, contas, parcelas, custos do veículo,
          tributos e reserva. Resultado: <strong>{formatCurrency(result.monthly_need)}</strong>{' '}
          líquidos — o que precisa cair na sua conta.
        </li>
        <li>
          Dividimos pelos {settings.planned_workdays} dias planejados: meta diária base de{' '}
          <strong>{formatCurrency(result.base_daily_target)}</strong>.
        </li>
        <li>
          Todo dia recalculamos: o que falta (descontando o recebido até ontem) dividido pelos dias
          planejados que restam, contando hoje. É a <strong>meta de hoje</strong>.
        </li>
        <li>
          Ganhos lançados como <em>bruto</em> são convertidos pela taxa de{' '}
          {formatPercent(settings.platform_rate)}. Ganhos lançados como <em>líquido</em> não têm a
          taxa descontada de novo.
        </li>
      </ol>
      <p className={styles.policy}>
        Política de cálculo {result.policy_version}. Itens com selo de estimativa vêm dos parâmetros
        e são substituídos automaticamente quando você cadastra os dados nos módulos (despesas,
        dívidas, veículo/aluguel e MEI).
      </p>
    </details>
  )
}

function Line({
  label,
  value,
  source,
}: {
  label: string
  value: string
  source?: CommitmentSource
}) {
  return (
    <div className={styles.line}>
      <dt>
        {label}
        {source && (
          <span
            className={source === 'structured' ? styles.sourceStructured : styles.sourceEstimate}
          >
            {source === 'structured' ? 'Cadastrado' : 'Estimativa'}
          </span>
        )}
      </dt>
      <dd className="tabular">{formatCurrency(value)}</dd>
    </div>
  )
}

function Stat({
  label,
  value,
  tone,
}: {
  label: string
  value: string
  tone?: 'green' | 'amber' | 'red'
}) {
  return (
    <div className={styles.stat}>
      <dt>{label}</dt>
      <dd className={`tabular ${tone ? styles[`text_${tone}`] : ''}`}>{value}</dd>
    </div>
  )
}

const PERCENT_FORMATTER = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 })

function formatPercent(value: string): string {
  return `${PERCENT_FORMATTER.format(Number(value))}%`
}
