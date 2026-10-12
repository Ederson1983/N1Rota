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

export interface EarningsPage extends PaginatedResource<Earning> {
  period: { month: string }
}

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
}
