import { useCallback, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { GoalTargets } from '../../lib/api/contracts'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useAuthenticatedSession } from '../session/SessionContext'
import { fetchGoals, saveGoals } from './goalsApi'
import { GoalsForm } from './GoalsForm'
import { targetsToForm } from './goalsFormModel'
import { GoalsView } from './GoalsView'
import styles from '../../components/layout/PageActions.module.css'

const MONTH_LENGTH = 7

/** Metas (M04): definição por competência e progresso calculado no servidor. */
export function GoalsPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)
  const [editing, setEditing] = useState(false)
  const [refreshToken, setRefreshToken] = useState(0)

  const loader = useCallback(
    (signal: AbortSignal) => fetchGoals(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const goals = useApiResource(loader, refreshToken)

  async function handleSave(targets: GoalTargets) {
    await saveGoals(activeProfile.id, month, targets)
    notify('Metas salvas!')
    setEditing(false)
    setRefreshToken((token) => token + 1)
  }

  return (
    <>
      <PageHeader
        title="Metas"
        subtitle="Acompanhe metas diárias, semanais e mensais"
        actions={
          <MonthNavigator
            month={month}
            maxMonth={currentMonth}
            onChange={(next) => {
              setEditing(false)
              setMonth(next)
            }}
          />
        }
      />
      {goals.isLoading ? (
        <LoadingState label="Calculando progresso…" />
      ) : goals.error || goals.data === null ? (
        <ErrorState error={goals.error ?? ApiError.network()} onRetry={goals.reload} />
      ) : goals.data.effective_from === null || editing ? (
        <Card title="Definir metas" titleId="goals-form-title">
          <GoalsForm
            key={`${activeProfile.id}-${month}`}
            initialValues={targetsToForm(goals.data.targets)}
            month={month}
            onSubmit={handleSave}
            onCancel={goals.data.effective_from === null ? undefined : () => setEditing(false)}
          />
        </Card>
      ) : (
        <>
          <GoalsView progress={goals.data} />
          <div className={styles.actions}>
            <Button variant="ghost" icon="edit" onClick={() => setEditing(true)}>
              Editar metas
            </Button>
          </div>
        </>
      )}
    </>
  )
}
