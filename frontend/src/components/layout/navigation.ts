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
 * Estrutura dos 13 módulos preservada do Rota Livre. Itens sem rota
 * aparecem desabilitados ("Em breve") — nunca simulados.
 */
export const NAV_SECTIONS: NavSection[] = [
  {
    title: 'Financeiro',
    items: [
      { id: 'dashboard', label: 'Dashboard', icon: 'dashboard', to: '/' },
      { id: 'earnings', label: 'Ganhos', icon: 'earnings', to: '/ganhos' },
      { id: 'daily-target', label: 'Meta do Dia', icon: 'dailyTarget', to: '/regua' },
      { id: 'goals', label: 'Metas', icon: 'goals', to: '/metas' },
    ],
  },
  {
    title: 'Custos',
    items: [
      { id: 'operating-costs', label: 'Custos operacionais', icon: 'costs', to: '/custos' },
      { id: 'personal-expenses', label: 'Despesas pessoais', icon: 'home', to: '/despesas' },
      { id: 'debts', label: 'Dívidas & parcelas', icon: 'card', to: '/dividas' },
    ],
  },
  {
    title: 'Veículo',
    items: [
      { id: 'rental', label: 'Aluguel semanal', icon: 'rental', onlyFor: 'renter', to: '/aluguel' },
      {
        id: 'maintenance',
        label: 'Manutenção',
        icon: 'maintenance',
        onlyFor: 'owner',
        to: '/manutencao',
      },
      {
        id: 'vehicle',
        label: 'Veículo & depreciação',
        icon: 'vehicle',
        onlyFor: 'owner',
        to: '/veiculo',
      },
    ],
  },
  {
    title: 'Fiscal',
    items: [
      { id: 'mei', label: 'MEI & impostos', icon: 'tax', to: '/mei' },
      { id: 'reports', label: 'Relatórios', icon: 'report', to: '/relatorios' },
    ],
  },
  {
    title: 'Conta',
    items: [
      { id: 'profile', label: 'Meu perfil', icon: 'user', to: '/perfil' },
      { id: 'subscription', label: 'Assinatura', icon: 'card', to: '/assinatura' },
      { id: 'support', label: 'Ajuda e suporte', icon: 'alert', to: '/suporte' },
    ],
  },
]

/** Área do Programa de Avaliação: só aparece para quem participa ou participou. */
const EVALUATION_ITEM: NavItem = {
  id: 'evaluation',
  label: 'Avaliar o N1Rota',
  icon: 'handshake',
  to: '/avaliar',
}

export function sectionsForProfile(
  profileType: ProfileType,
  options: { evaluation?: boolean } = {},
): NavSection[] {
  return NAV_SECTIONS.map((section) => ({
    ...section,
    items: [
      ...section.items.filter((item) => !item.onlyFor || item.onlyFor === profileType),
      ...(section.title === 'Conta' && options.evaluation ? [EVALUATION_ITEM] : []),
    ],
  })).filter((section) => section.items.length > 0)
}
