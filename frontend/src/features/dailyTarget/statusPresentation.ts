import type { IconName } from '../../components/icons/Icon'
import type { ProgressTone } from '../../components/ui/ProgressBar'
import type { DailyTargetStatus } from '../../lib/api/contracts'

interface StatusPresentation {
  label: string
  tone: ProgressTone
  icon: IconName
}

/** Texto + ícone + cor: o status nunca depende só da cor. */
export const STATUS_PRESENTATION: Record<DailyTargetStatus, StatusPresentation> = {
  met_today: { label: 'Meta de hoje atingida', tone: 'green', icon: 'check' },
  on_track: { label: 'No caminho certo', tone: 'amber', icon: 'dailyTarget' },
  behind: { label: 'Precisa acelerar', tone: 'red', icon: 'alert' },
  goal_reached: { label: 'Necessidade do mês coberta', tone: 'green', icon: 'check' },
  no_days_left: { label: 'Sem dias planejados restantes', tone: 'red', icon: 'alert' },
  month_closed: { label: 'Mês encerrado', tone: 'blue', icon: 'report' },
}
