import type { InsurancePeriod, OperatingExpenseCategory } from '../../lib/api/contracts'

/** Categorias de custo (Rota Livre + seguro do veículo). */
export const COST_CATEGORY_LABELS: Record<OperatingExpenseCategory, string> = {
  fuel: 'Combustível',
  car_wash: 'Lavagem',
  toll: 'Pedágio',
  parking: 'Estacionamento',
  fine: 'Multa',
  vehicle_insurance: 'Seguro do Veículo',
  other: 'Outros',
}

export const INSURANCE_PERIOD_LABELS: Record<InsurancePeriod, string> = {
  monthly: 'Mensal',
  annual: 'Anual',
}

export const COST_CATEGORIES = Object.keys(COST_CATEGORY_LABELS) as OperatingExpenseCategory[]
