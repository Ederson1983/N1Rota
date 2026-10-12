import type { ProfileType } from '../../lib/api/contracts'
import type { IconName } from '../icons/Icon'

export interface NavItem {
  id: string
  label: string
  icon: IconName
  /** Rota implementada. Sem rota, o módulo aparece como "Em breve". */
  to?: string
  /** Restrição por modalidade, como na sidebar original. */
  onlyFor?: ProfileType
}

export interface NavSection {
  title: string
  items: NavItem[]
}

/**
 * Estrutura dos 13 módulos preservada do Rota Livre. Módulos ainda não
 * entregues ficam visíveis porém desabilitados — nunca simulados.
 */
export const NAV_SECTIONS: NavSection[] = [
  {
    title: 'Financeiro',
    items: [
      { id: 'dashboard', label: 'Dashboard', icon: 'dashboard', to: '/' },
      { id: 'earnings', label: 'Ganhos', icon: 'earnings', to: '/ganhos' },
      { id: 'daily-target', label: 'Régua do Dia', icon: 'dailyTarget', to: '/regua' },
      { id: 'goals', label: 'Metas', icon: 'goals', to: '/metas' },
    ],
  },
  {
    title: 'Custos',
    items: [
      { id: 'operating-costs', label: 'Custos operacionais', icon: 'costs', to: '/custos' },
      { id: 'personal-expenses', label: 'Despesas pessoais', icon: 'home' },
      { id: 'debts', label: 'Dívidas & parcelas', icon: 'card' },
    ],
  },
  {
    title: 'Veículo',
    items: [
      { id: 'rental', label: 'Aluguel semanal', icon: 'rental', onlyFor: 'renter' },
      { id: 'maintenance', label: 'Manutenção', icon: 'maintenance', onlyFor: 'owner' },
      { id: 'vehicle', label: 'Veículo & depreciação', icon: 'vehicle', onlyFor: 'owner' },
    ],
  },
  {
    title: 'Fiscal',
    items: [
      { id: 'mei', label: 'MEI & impostos', icon: 'tax' },
      { id: 'reports', label: 'Relatórios', icon: 'report' },
    ],
  },
  {
    title: 'Conta',
    items: [{ id: 'profile', label: 'Meu perfil', icon: 'user', to: '/perfil' }],
  },
]

export function sectionsForProfile(profileType: ProfileType): NavSection[] {
  return NAV_SECTIONS.map((section) => ({
    ...section,
    items: section.items.filter((item) => !item.onlyFor || item.onlyFor === profileType),
  })).filter((section) => section.items.length > 0)
}
