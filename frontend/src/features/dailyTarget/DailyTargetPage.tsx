import { useCallback, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { FinancialSettingsInput } from '../../lib/api/contracts'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { PROFILE_LABELS } from '../profiles/labels'
import { useAuthenticatedSession } from '../session/SessionContext'
import { fetchDailyTarget, saveFinancialSettings } from './dailyTargetApi'
import { DailyTargetView } from './DailyTargetView'
import { SettingsForm } from './SettingsForm'
import { emptySettingsForm, settingsToForm } from './settingsFormModel'
import styles from '../../components/layout/PageActions.module.css'

const MONTH_LENGTH = 7

/** Régua do Dia (M03): quanto receber hoje para fechar o mês. */
export function DailyTargetPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)
  const [editing, setEditing] = useState(false)
  const [refreshToken, setRefreshToken] = useState(0)

  const loader = useCallback(
    (signal: AbortSignal) => fetchDailyTarget(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const target = useApiResource(loader, refreshToken)

  async function handleSave(input: FinancialSettingsInput) {
    await saveFinancialSettings(activeProfile.id, input)
    notify('Régua configurada!')
    setEditing(false)
    setRefreshToken((token) => token + 1)
  }

  return (
    <>
      <PageHeader
        title="Régua do Dia"
        subtitle={`Quanto você precisa receber hoje para fechar o mês no verde · ${PROFILE_LABELS[activeProfile.profile_type]}`}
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
      {target.isLoading ? (
        <LoadingState label="Calculando a Régua…" />
      ) : target.error || target.data === null ? (
        <ErrorState error={target.error ?? ApiError.network()} onRetry={target.reload} />
      ) : target.data.settings === null || target.data.result === null || editing ? (
        <Card
          title={target.data.configured ? 'Configurar Régua' : 'Configure sua Régua do Dia'}
          titleId="settings-title"
        >
          {!target.data.configured && (
            <EmptyState
              icon="dailyTarget"
              title="Ainda não há parâmetros para este perfil"
              description="Informe quanto você precisa no mês e quantos dias pretende trabalhar. A meta de cada dia é calculada a partir disso."
            />
          )}
          <SettingsForm
            key={`${activeProfile.id}-${month}`}
            initialValues={
              target.data.settings ? settingsToForm(target.data.settings) : emptySettingsForm()
            }
            month={month}
            profileType={activeProfile.profile_type}
            onSubmit={handleSave}
            onCancel={target.data.configured ? () => setEditing(false) : undefined}
          />
        </Card>
      ) : (
        <>
          <DailyTargetView
            result={target.data.result}
            settings={target.data.settings}
            sources={target.data.sources}
          />
          <div className={styles.actions}>
            <Button variant="ghost" icon="edit" onClick={() => setEditing(true)}>
              Ajustar parâmetros
            </Button>
          </div>
        </>
      )}
    </>
  )
}
