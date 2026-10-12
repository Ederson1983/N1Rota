import type { AmountBasis, Platform, Shift } from '../../lib/api/contracts'

/** Rótulos preservados do formulário original do Rota Livre. */
export const PLATFORM_LABELS: Record<Platform, string> = {
  uber: 'Uber',
  ninety_nine: '99',
  indrive: 'InDrive',
  private: 'Particular',
}

export const SHIFT_LABELS: Record<Shift, string> = {
  morning: 'Manhã',
  afternoon: 'Tarde',
  night: 'Noite',
  dawn: 'Madrugada',
  full_day: 'Dia todo',
}

export const AMOUNT_BASIS_LABELS: Record<AmountBasis, string> = {
  net: 'Líquido',
  gross: 'Bruto',
}

export const PLATFORMS = Object.keys(PLATFORM_LABELS) as Platform[]
export const SHIFTS = Object.keys(SHIFT_LABELS) as Shift[]
export const AMOUNT_BASES = Object.keys(AMOUNT_BASIS_LABELS) as AmountBasis[]
