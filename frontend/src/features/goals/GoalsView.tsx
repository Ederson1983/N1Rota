import { Link } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { Icon } from '../../components/icons/Icon'
import { ProgressBar, type ProgressTone } from '../../components/ui/ProgressBar'
import type { GoalMetric, GoalMetricProgress, GoalProgress } from '../../lib/api/contracts'
import {
  formatCompactMoney,
  formatCurrency,
  formatDistance,
  formatDuration,
  formatInteger,
  formatShortDate,
  parseCivilDate,
} from '../../lib/format'
import styles from './GoalsView.module.css'

interface MetricPresentation {
  label: string
  tone: ProgressTone
  format(value: string): string
}

const money = (value: string) => formatCurrency(value)

/** Cores das barras do Rota Livre (verde, âmbar, azul, roxo, verde-água). */
const METRICS: Record<GoalMetric, MetricPresentation> = {
  received: { label: 'Recebido', tone: 'green', format: money },
  gross_revenue: { label: 'Faturamento bruto', tone: 'green', format: money },
  operating_result: { label: 'Resultado após custos', tone: 'amber', format: money },
  distance_km: { label: 'Km rodados', tone: 'blue', format: (value) => formatDistance(value) },
  rides: { label: 'Corridas', tone: 'purple', format: (value) => formatInteger(Number(value)) },
  worked_minutes: {
    label: 'Horas trabalhadas',
    tone: 'teal',
    format: (value) => formatDuration(Number(value)),
  },
  savings: { label: 'Economia', tone: 'amber', format: money },
}

const UNAVAILABLE_MESSAGES = {
  platform_rate_not_configured:
    'Configure a taxa da plataforma na Régua do Dia para medir o faturamento bruto.',
  requires_personal_expenses_module:
    'A medição da economia depende do módulo de despesas pessoais (próxima fase).',
} as const

const WEEKDAY_FORMATTER = new Intl.DateTimeFormat('pt-BR', { weekday: 'short', timeZone: 'UTC' })

export function GoalsView({ progress }: { progress: GoalProgress }) {
  const definedMonthly = progress.monthly.filter((metric) => metric.target !== null)

  return (
    <div className={styles.view}>
      {progress.unconverted_gross_amount !== '0.00' && (
        <Alert tone="warning">
          {formatCurrency(progress.unconverted_gross_amount)} foram lançados como valor bruto e não
          entram no recebido até você informar a taxa da plataforma na{' '}
          <Link to="/regua">Régua do Dia</Link>.
        </Alert>
      )}

      <Card title="Semana atual" titleId="week-title">
        <ol className={styles.week} aria-label="Recebido por dia da semana">
          {progress.week_days.map((day) => (
            <li
              key={day.date}
              className={[
                styles.day,
                day.is_today && styles.today,
                day.met_daily_goal && styles.met,
              ]
                .filter(Boolean)
                .join(' ')}
            >
              <span className={styles.dayName}>
                {WEEKDAY_FORMATTER.format(parseCivilDate(day.date))}
              </span>
              <span
                className={`${styles.dayValue} tabular`}
                aria-label={day.received === '0.00' ? 'Sem ganhos' : formatCurrency(day.received)}
              >
                {day.received === '0.00' ? '—' : formatCompactMoney(day.received)}
              </span>
              {day.met_daily_goal && (
                <span className={styles.dayMet}>
                  <Icon name="check" size={12} label="Meta diária atingida" />
                </span>
              )}
            </li>
          ))}
        </ol>
        <div className={styles.periods}>
          <PeriodProgress title="Esta semana" metric={progress.week} />
          {progress.today && <PeriodProgress title="Hoje" metric={progress.today} />}
        </div>
      </Card>

      <div className={styles.columns}>
        <Card title="Progresso do mês" titleId="month-goals-title">
          {definedMonthly.length === 0 ? (
            <p className={styles.muted}>Defina metas mensais para acompanhar o progresso.</p>
          ) : (
            <ul className={styles.metrics}>
              {definedMonthly.map((metric) => (
                <MonthlyMetric key={metric.metric} metric={metric} />
              ))}
            </ul>
          )}
        </Card>

        <Card title="Últimas 4 semanas" titleId="recent-weeks-title">
          <RecentWeeks weeks={progress.recent_weeks} />
        </Card>
      </div>
    </div>
  )
}

function MonthlyMetric({ metric }: { metric: GoalMetricProgress }) {
  const presentation = METRICS[metric.metric]

  return (
    <li className={styles.metric}>
      <div className={styles.metricHeader}>
        <span>{presentation.label}</span>
        {metric.actual !== null && metric.target !== null ? (
          <span className={`${styles.metricValue} tabular`}>
            {presentation.format(metric.actual)} / {presentation.format(metric.target)}{' '}
            <strong>({metric.progress_percent}%)</strong>
          </span>
        ) : (
          <span className={styles.muted}>Meta {presentation.format(metric.target ?? '0')}</span>
        )}
      </div>
      {metric.progress_percent !== null ? (
        <ProgressBar
          percent={metric.progress_percent}
          tone={presentation.tone}
          label={presentation.label}
        />
      ) : (
        metric.unavailable_reason && (
          <p className={styles.unavailable}>{UNAVAILABLE_MESSAGES[metric.unavailable_reason]}</p>
        )
      )}
    </li>
  )
}

function PeriodProgress({ title, metric }: { title: string; metric: GoalMetricProgress }) {
  return (
    <div className={styles.period}>
      <div className={styles.metricHeader}>
        <span>{title}</span>
        <span className={`${styles.metricValue} tabular`}>
          {formatCurrency(metric.actual ?? '0')}
          {metric.target !== null && <> / {formatCurrency(metric.target)}</>}
        </span>
      </div>
      {metric.progress_percent !== null ? (
        <ProgressBar
          percent={metric.progress_percent}
          tone={metric.progress_percent >= 100 ? 'green' : 'amber'}
          label={`Meta: ${title.toLowerCase()}`}
        />
      ) : (
        <p className={styles.muted}>Sem meta definida.</p>
      )}
    </div>
  )
}

function RecentWeeks({ weeks }: { weeks: GoalProgress['recent_weeks'] }) {
  // Largura relativa apenas visual; os valores exibidos vêm da API.
  const largest = Math.max(...weeks.map((week) => Number(week.received)), 1)

  return (
    <ul className={styles.metrics}>
      {weeks.map((week, index) => (
        <li key={week.start} className={styles.metric}>
          <div className={styles.metricHeader}>
            <span>
              {index === weeks.length - 1
                ? 'Esta semana'
                : `${formatShortDate(week.start)} a ${formatShortDate(week.end)}`}
            </span>
            <span className={`${styles.metricValue} tabular`}>{formatCurrency(week.received)}</span>
          </div>
          <ProgressBar
            percent={(Number(week.received) / largest) * 100}
            tone="amber"
            label={`Recebido na semana de ${formatShortDate(week.start)}`}
          />
        </li>
      ))}
    </ul>
  )
}
