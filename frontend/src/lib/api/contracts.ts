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
export type OperatingExpenseCategory =
  'fuel' | 'car_wash' | 'toll' | 'parking' | 'fine' | 'vehicle_insurance' | 'other'

/** Periodicidade do seguro do veículo (define o equivalente mensal de referência). */
export type InsurancePeriod = 'monthly' | 'annual'

export interface Resource<T> {
  data: T
}

export interface User {
  id: string
  name: string
  email: string
  email_verified: boolean
  /** Telefone/WhatsApp opcional em E.164 (+55...). */
  phone?: string | null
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

/** Dashboard: ganhos + custos + resultado do mês (inclui os blocos de MonthlyFinancials). */
export interface MonthlySummary extends MonthlyFinancials {
  period: { month: string; start: string; end: string }
  /** Limite do MEI no ano corrente (só a partir de 75%); ausente em respostas antigas. */
  mei_alert?: MeiDashboardAlert | null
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
    work_costs_total: DecimalString
    operating_result: DecimalString
    operating_result_per_km: DecimalString | null
    final_balance: DecimalString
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
  insurance_period: InsurancePeriod | null
  installment_number: number | null
  installments_count: number | null
  /** Referência gerencial do seguro; o desembolso é sempre `amount`. */
  insurance: {
    cycle_total: DecimalString
    monthly_equivalent: DecimalString
    remaining_installments: number | null
  } | null
  created_at: string | null
  updated_at: string | null
}

export interface OperatingExpenseInput {
  expense_date: string
  category: OperatingExpenseCategory
  description: string | null
  amount: DecimalString
  fuel_liters: DecimalString | null
  insurance_period: InsurancePeriod | null
  installment_number: number | null
  installments_count: number | null
}

export type OperatingExpensesPage = MonthPage<OperatingExpense>

/** Parâmetros da Meta do Dia (identificador interno: daily target) vigentes a partir de effective_from (YYYY-MM). */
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
  sources: Record<
    'personal_expenses' | 'debt_installments' | 'operating_costs' | 'taxes',
    CommitmentSource
  > | null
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
  /** Vazio remove; ausente mantém o atual. */
  phone?: string | null
  platforms: Platform[]
  timezone: string
}

// ---------------------------------------------------------------- Sprint 03

export type PersonalExpenseCategory =
  | 'housing'
  | 'utilities'
  | 'food'
  | 'health'
  | 'education'
  | 'leisure'
  | 'personal_transport'
  | 'other'

export type PaymentStatus = 'paid' | 'pending' | 'overdue'

export interface PersonalExpenseInput {
  category: PersonalExpenseCategory
  subcategory: string
  description: string | null
  amount: DecimalString
  expense_type: 'fixed' | 'variable'
  is_recurring: boolean
  due_day: number
  start_month: string
  end_month: string | null
}

export interface PersonalExpense extends PersonalExpenseInput {
  id: string
  profile_id: string
}

export interface PersonalExpenseMonthItem extends PersonalExpense {
  due_date: string
  status: PaymentStatus
  payment: { amount_paid: DecimalString; paid_at: string } | null
}

export interface PersonalExpensesMonth {
  data: PersonalExpenseMonthItem[]
  period: { month: string }
  summary: {
    planned_total: DecimalString
    paid_total: DecimalString
    pending_total: DecimalString
    overdue_total: DecimalString
    overdue_count: number
    by_category: Array<{
      category: PersonalExpenseCategory
      count: number
      amount_total: DecimalString
    }>
  }
  catalog: Record<PersonalExpenseCategory, string[]>
}

export interface DebtInput {
  description: string
  creditor: string | null
  total_amount: DecimalString
  installment_amount: DecimalString
  installments_count: number
  first_due_date: string
}

export interface DebtInstallment {
  number: number
  due_date: string
  amount: DecimalString
  paid_amount: DecimalString | null
  paid_at: string | null
  status: PaymentStatus
}

export interface Debt extends DebtInput {
  id: string
  profile_id: string
  paid_count: number
  paid_total: DecimalString
  remaining_count: number
  remaining_balance: DecimalString
  overdue_count: number
  next_due_date: string | null
  progress_percent: number
  installments?: DebtInstallment[]
}

export interface DebtsSummary {
  month_due_total: DecimalString
  month_paid_total: DecimalString
  month_due_count: number
  month_paid_count: number
  outstanding_balance: DecimalString
  overdue_total: DecimalString
  overdue_count: number
}

export interface DebtsOverview {
  data: Debt[]
  summary: DebtsSummary
}

export interface RentalSettingsInput {
  month: string
  weekly_amount: DecimalString
  workdays_per_week: number
  daily_fuel_estimate: DecimalString | null
  other_monthly_costs: DecimalString | null
}

export interface RentalEstimate {
  rent_monthly: DecimalString
  fuel_monthly: DecimalString
  other_monthly: DecimalString
  total: DecimalString
  cost_per_workday: DecimalString
}

export interface RentalPayment {
  id: string
  period_start: string
  period_end: string
  amount: DecimalString
  workdays: number
  cost_per_workday: DecimalString
  paid_at: string
}

export interface RentalOverview {
  month: string
  settings: (Omit<RentalSettingsInput, 'month'> & { effective_from: string }) | null
  estimate: RentalEstimate | null
  month_paid_total: DecimalString
  month_payments_count: number
  payments: RentalPayment[]
}

export interface RentalPaymentInput {
  period_start: string
  amount: DecimalString
  workdays: number
  paid_at: string
}

export interface VehicleInput {
  display_name: string
  model_year: number | null
  acquisition_value: DecimalString
  residual_value: DecimalString
  depreciation_km: number
  current_odometer_km: DecimalString | null
  monthly_km: DecimalString | null
  ipva_monthly: DecimalString | null
  insurance_monthly: DecimalString | null
  financing_monthly: DecimalString | null
  fuel_monthly: DecimalString | null
}

export interface VehicleCostsBreakdown {
  depreciation: DecimalString
  fixed: DecimalString
  fuel: DecimalString
  total: DecimalString
  per_day: DecimalString
  per_km: DecimalString | null
}

export interface VehicleOverview {
  default_depreciation_km: number
  vehicle: VehicleInput | null
  costs: VehicleCostsBreakdown | null
}

export type MaintenanceType =
  | 'general_review'
  | 'oil_change'
  | 'tires'
  | 'brakes'
  | 'suspension'
  | 'electrical'
  | 'bodywork'
  | 'other'

export interface MaintenanceInput {
  service_date: string
  service_type: MaintenanceType
  description: string | null
  odometer_km: DecimalString | null
  cost: DecimalString
  next_service_km: DecimalString | null
  workshop: string | null
}

export interface MaintenanceRecord extends MaintenanceInput {
  id: string
}

export interface MaintenanceOverview {
  records: MaintenanceRecord[]
  reference_odometer_km: DecimalString | null
  total_cost: DecimalString
  alerts: Array<{
    service_type: MaintenanceType
    next_service_km: DecimalString
    remaining_km: DecimalString
    status: 'soon' | 'overdue'
  }>
}

export interface MeiRecordInput {
  gross_revenue: DecimalString
  das_amount: DecimalString | null
  das_paid_at: string | null
  platform_withholding: DecimalString | null
}

export interface MeiRecord extends MeiRecordInput {
  month: string
  net: DecimalString
}

/** Situação do faturamento do ano frente ao limite INFORMADO (faixas em reais exatos). */
export type MeiLimitStatus =
  'not_configured' | 'normal' | 'attention' | 'critical' | 'reached' | 'exceeded'

export interface MeiOverview {
  year: number
  /** Limite do ano consultado; null quando não informado para esse ano. */
  annual_limit: DecimalString | null
  /** "legacy" = copiado do antigo valor único; "user" = informado para o ano. */
  annual_limit_source: 'legacy' | 'user' | null
  records: MeiRecord[]
  summary: {
    gross_revenue_total: DecimalString
    das_total: DecimalString
    withholding_total: DecimalString
    das_pending_count: number
    limit_status: MeiLimitStatus
    /** Só exibição (2 casas, truncado). As faixas usam limit_status. */
    limit_used_percent: DecimalString | null
    /** Nunca negativo: com excesso fica 0,00 e o excedente vem em limit_excess. */
    limit_remaining: DecimalString | null
    limit_excess: DecimalString | null
  }
}

/** Aviso resumido do limite do MEI no Dashboard (ano corrente, a partir de 75%). */
export interface MeiDashboardAlert {
  year: number
  status: Exclude<MeiLimitStatus, 'not_configured' | 'normal'>
  used_percent: DecimalString | null
  excess: DecimalString | null
}

export interface MonthlyFinancials {
  vehicle: { maintenance_total: DecimalString; rental_paid_total: DecimalString }
  personal_expenses: PersonalExpensesMonth['summary']
  debts: DebtsSummary
}

export interface MonthlyReport extends MonthlySummary {
  kpis: Record<
    | 'received_per_ride'
    | 'received_per_hour'
    | 'received_per_km'
    | 'received_per_worked_day'
    | 'result_per_hour',
    DecimalString | null
  >
  mei: {
    gross_revenue: DecimalString
    das_amount: DecimalString
    das_paid: 'yes' | 'no'
    platform_withholding: DecimalString
  } | null
  comparison: {
    previous_month: string
    metrics: Array<{
      metric: 'received_net' | 'work_costs_total' | 'operating_result' | 'final_balance'
      current: DecimalString
      previous: DecimalString
      difference: DecimalString
      percent: number | null
    }>
  }
}

export type CommitmentSource = 'structured' | 'estimate'

// Billing (Sprint 04) ---------------------------------------------------------

export type SubscriptionStatus =
  'pending' | 'active' | 'past_due' | 'suspended' | 'canceled' | 'expired'

export interface BillingPlan {
  code: string
  name: string
  description: string | null
  price_amount: string
  currency: string
  billing_interval: 'month' | 'year'
}

export interface BillingTransaction {
  id: string
  /** Contratação, renovação ou outra cobrança. */
  kind?: 'first_payment' | 'renewal' | 'charge'
  status: 'pending' | 'succeeded' | 'failed' | 'refunded' | 'canceled'
  amount: string
  currency: string
  /** Transação do provedor de simulação: nunca é cobrança real. */
  is_simulated: boolean
  failure_reason: string | null
  occurred_at: string
}

export interface BillingSubscription {
  id: string
  status: SubscriptionStatus
  plan: BillingPlan
  provider: string
  /** Forma de pagamento (provedores reais); null nas simuladas. */
  payment_method?: BillingPaymentMethod | null
  is_simulated: boolean
  current_period_start: string | null
  current_period_end: string | null
  canceled_at: string | null
  ended_at: string | null
  /** Condições contratadas (o catálogo pode mudar depois). */
  contract: {
    price_amount: string
    currency: string
    billing_interval: 'month' | 'year'
    contracted_at: string | null
    billing_anchor_day: number | null
    /** Versão do Contrato de Assinatura aceita na contratação. */
    document: { title: string; version: number; body_hash: string } | null
  }
  cancellation: {
    requested_at: string | null
    effective_at: string | null
    source: 'user' | 'admin' | 'system' | 'provider' | null
  }
  next_charge_at: string | null
  actions: {
    can_cancel: boolean
    can_revoke_cancellation: boolean
    /** Direito de arrependimento (7 dias após o primeiro pagamento). */
    can_withdraw: boolean
    withdrawal_until: string | null
    /** Plano único: sem troca de plano. */
    can_change_plan: boolean
    /** Cartão ↔ Pix a partir da próxima cobrança. */
    can_update_payment_method: boolean
  }
  history: {
    from_status: SubscriptionStatus | null
    to_status: SubscriptionStatus
    source: 'system' | 'provider' | 'user' | 'admin'
    reason:
      | 'cancel_requested'
      | 'cancel_revoked'
      | 'cancel_effective'
      | 'withdrawal'
      | 'account_deletion'
      | 'payment_method_changed'
      | null
    occurred_at: string
  }[]
  transactions: BillingTransaction[]
}

/** Cartão recorrente ou Pix mensal manual. */
export type BillingPaymentMethod = 'credit_card' | 'pix'

/** Código Pix da cobrança pendente: gerar o código não é pagamento. */
export interface BillingPixCode {
  amount: DecimalString
  currency: string
  payload: string
  encoded_image: string
  expiration_date: string | null
}

export interface BillingOverview {
  license?: {
    revocation?: { notice_at: string; effective_at: string } | null
    kind: 'courtesy'
    status: 'active' | 'expired' | 'revoked' | 'pending'
    starts_at: string
    ends_at: string | null
    ended_at: string | null
    months: 6 | 12 | null
  } | null
  access: {
    level: 'full' | 'read_only'
    reason: string
    enforced: boolean
    /** Pagamento em atraso: acesso completo até este instante (tolerância). */
    grace_until?: string | null
    grace_days?: number
  }
  gateway: {
    available: boolean
    simulated: boolean
    provider: string | null
    /** Provedor real (Asaas): exige CPF/CNPJ do pagador, repassado e não gravado. */
    requires_document: boolean
    payment_methods: BillingPaymentMethod[]
  }
  subscription: BillingSubscription | null
  plans: BillingPlan[]
}
