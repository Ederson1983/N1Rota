import type { OperatingExpenseCategory } from '../../lib/api/contracts'

/** Categorias de custo do Rota Livre. */
export const COST_CATEGORY_LABELS: Record<OperatingExpenseCategory, string> = {
  fuel: 'Combustível',
  car_wash: 'Lavagem',
  toll: 'Pedágio',
  parking: 'Estacionamento',
  fine: 'Multa',
  other: 'Outros',
}

export const COST_CATEGORIES = Object.keys(COST_CATEGORY_LABELS) as OperatingExpenseCategory[]
