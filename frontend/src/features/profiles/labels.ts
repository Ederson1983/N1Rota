import type { ProfileType } from '../../lib/api/contracts'

/** Textos dos perfis de veículo preservados do setup do Rota Livre. */
export const PROFILE_LABELS: Record<ProfileType, string> = {
  owner: 'Carro próprio',
  renter: 'Carro alugado',
}

export const PROFILE_DESCRIPTIONS: Record<ProfileType, string> = {
  owner: 'Depreciação e manutenção',
  renter: 'Aluguel semanal rateado',
}

export const PROFILE_TYPES: ProfileType[] = ['owner', 'renter']
