import type { MaintenanceType, PersonalExpenseCategory } from '../lib/api/contracts'

/** Categorias de despesas pessoais do Rota Livre. */
export const PERSONAL_CATEGORY_LABELS: Record<PersonalExpenseCategory, string> = {
  housing: 'Moradia',
  utilities: 'Utilidades',
  food: 'Alimentação',
  health: 'Saúde',
  education: 'Educação',
  leisure: 'Lazer',
  personal_transport: 'Transporte pessoal',
  other: 'Outros',
}

export const PERSONAL_CATEGORIES = Object.keys(
  PERSONAL_CATEGORY_LABELS,
) as PersonalExpenseCategory[]

/** Tipos de manutenção do Rota Livre. */
export const MAINTENANCE_LABELS: Record<MaintenanceType, string> = {
  general_review: 'Revisão geral',
  oil_change: 'Troca de óleo',
  tires: 'Pneus',
  brakes: 'Freios',
  suspension: 'Suspensão',
  electrical: 'Elétrica',
  bodywork: 'Funilaria',
  other: 'Outros',
}

export const MAINTENANCE_TYPES = Object.keys(MAINTENANCE_LABELS) as MaintenanceType[]
