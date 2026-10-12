/**
 * Contratos da API /api/v1 (espelham os Resources do Laravel).
 * Valores monetários chegam como string decimal exata ("187.35") e só são
 * convertidos para exibição; nenhum cálculo financeiro ocorre no frontend.
 */

export type DecimalString = string

export type ProfileType = 'owner' | 'renter'
export type ProfileStatus = 'active' | 'archived'
export type Platform = 'uber' | 'ninety_nine' | 'indrive' | 'private'
export type Shift = 'morning' | 'afternoon' | 'night' | 'dawn' | 'full_day'
export type AmountBasis = 'net' | 'gross'
export type OperatingExpenseCategory = 'fuel' | 'car_wash' | 'toll' | 'parking' | 'fine' | 'other'

export interface Resource<T> {
  data: T
}

export interface User {
  id: string
  name: string
  email: string
  email_verified: boolean
}

export interface DriverProfile {
  id: string
  profile_type: ProfileType
  status: ProfileStatus
}

export interface TenantContext {
  tenant: {
    id: string
    display_name: string
    timezone: string
    city: string | null
    platforms: Platform[]
    /** Data civil corrente no fuso do tenant (YYYY-MM-DD). */
    today: string
  }
  membership: { role: string }
  profiles: DriverProfile[]
}

export interface Earning {
  id: string
  profile_id: string
  work_date: string
  platform: Platform
  shift: Shift
  amount: DecimalString
  amount_basis: AmountBasis
  tips: DecimalString
  received_total: DecimalString
  rides_count: number
  distance_km: DecimalString
  worked_minutes: number
  created_at: string | null
  updated_at: string | null
}

export interface EarningInput {
  work_date: string
  platform: Platform
  shift: Shift
  amount: DecimalString
  amount_basis: AmountBasis
  tips: DecimalString | null
  rides_count: number | null
  distance_km: DecimalString | null
  worked_minutes: number | null
}

export interface PaginatedResource<T> {
  data: T[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

export interface MonthPage<T> extends PaginatedResource<T> {
  period: { month: string }
}

export type EarningsPage = MonthPage<Earning>

export interface MonthlySummary {
  period: { month: string; start: string; end: string }
  totals: {
    entries_count: number
    worked_days: number
    amount_total: DecimalString
    tips_total: DecimalString
    received_total: DecimalString
    rides_count: number
    distance_km: DecimalString
    worked_minutes: number
  }
  by_amount_basis: Record<AmountBasis, DecimalString>
  by_platform: Array<{
    platform: Platform
    entries_count: number
    received_total: DecimalString
  }>
  costs: {
    entries_count: number
    amount_total: DecimalString
    fuel_liters: DecimalString
    by_category: Array<{
      category: OperatingExpenseCategory
      entries_count: number
      amount_total: DecimalString
    }>
  }
  results: {
    platform_rate_configured: boolean
    /** Recebido líquido: brutos convertidos pela taxa configurada. */
    received_net: DecimalString
    /** Valores brutos ainda não convertidos (sem taxa configurada). */
    unconverted_gross_amount: DecimalString
    operating_result: DecimalString
    operating_result_per_km: DecimalString | null
  }
}

export interface OperatingExpense {
  id: string
  profile_id: string
  expense_date: string
  category: OperatingExpenseCategory
  description: string | null
  amount: DecimalString
  fuel_liters: DecimalString | null
  created_at: string | null
  updated_at: string | null
}

export interface OperatingExpenseInput {
  expense_date: string
  category: OperatingExpenseCategory
  description: string | null
  amount: DecimalString
  fuel_liters: DecimalString | null
}

export type OperatingExpensesPage = MonthPage<OperatingExpense>

/** Parâmetros da Régua do Dia vigentes a partir de effective_from (YYYY-MM). */
export interface FinancialSettings {
  effective_from: string
  desired_income: DecimalString
  include_personal_expenses: boolean
  personal_expenses_monthly: DecimalString
  debt_installments_monthly: DecimalString
  operating_costs_monthly: DecimalString
  taxes_monthly: DecimalString
  reserve_percentage: DecimalString
  platform_rate: DecimalString
  planned_workdays: number
}

export type FinancialSettingsInput = Omit<FinancialSettings, 'effective_from'> & { month: string }

export type DailyTargetStatus =
  'goal_reached' | 'no_days_left' | 'month_closed' | 'met_today' | 'on_track' | 'behind'

export interface DailyTargetResult {
  policy_version: string
  status: DailyTargetStatus
  components: {
    desired_income: DecimalString
    personal_expenses: DecimalString | null
    debt_installments: DecimalString
    operating_costs: DecimalString
    taxes: DecimalString
    reserve: DecimalString
  }
  monthly_need: DecimalString
  monthly_gross_equivalent: DecimalString | null
  base_daily_target: DecimalString
  base_daily_target_gross: DecimalString | null
  received_month: DecimalString
  received_before_today: DecimalString
  received_today: DecimalString
  gross_converted_month: DecimalString
  remaining_month: DecimalString
  planned_workdays: number
  worked_days_before_today: number
  remaining_planned_days: number
  adjusted_daily_target: DecimalString | null
  remaining_today: DecimalString | null
  today_progress_percent: number | null
}

export interface DailyTarget {
  month: string
  configured: boolean
  settings: FinancialSettings | null
  result: DailyTargetResult | null
}

export type GoalMetric =
  | 'received'
  | 'gross_revenue'
  | 'operating_result'
  | 'distance_km'
  | 'rides'
  | 'worked_minutes'
  | 'savings'

export type GoalUnavailableReason =
  'platform_rate_not_configured' | 'requires_personal_expenses_module'

export interface GoalMetricProgress {
  metric: GoalMetric
  target: string | null
  actual: string | null
  progress_percent: number | null
  unavailable_reason: GoalUnavailableReason | null
}

export interface GoalTargets {
  monthly_received: DecimalString | null
  monthly_gross_revenue: DecimalString | null
  monthly_operating_result: DecimalString | null
  monthly_distance_km: DecimalString | null
  monthly_rides: number | null
  monthly_worked_minutes: number | null
  monthly_savings: DecimalString | null
  weekly_received: DecimalString | null
  daily_received: DecimalString | null
}

export interface GoalProgress {
  month: string
  effective_from: string | null
  targets: GoalTargets
  platform_rate_configured: boolean
  unconverted_gross_amount: DecimalString
  monthly: GoalMetricProgress[]
  week: GoalMetricProgress & { start: string; end: string }
  today: (GoalMetricProgress & { date: string }) | null
  week_days: Array<{
    date: string
    received: DecimalString
    is_today: boolean
    met_daily_goal: boolean
  }>
  recent_weeks: Array<{ start: string; end: string; received: DecimalString }>
}

export interface AccountInput {
  name: string
  city: string | null
  platforms: Platform[]
  timezone: string
}
