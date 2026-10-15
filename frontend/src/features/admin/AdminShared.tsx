import { useCallback, useState, type FormEvent, type ReactNode } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { SelectField, TextField } from '../../components/ui/Field'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { addNote, fetchNotes, type PeriodFilters } from './commercialApi'
import { useAdminResource } from './adminHooks'
import { useAdminSession } from './AdminSessionContext'
import { formatDateTime } from './labels'
import styles from './AdminPages.module.css'

const PRESETS = [
  { value: '7', label: 'Últimos 7 dias' },
  { value: '30', label: 'Últimos 30 dias' },
  { value: '90', label: 'Últimos 90 dias' },
  { value: '365', label: 'Últimos 12 meses' },
  { value: 'custom', label: 'Período personalizado' },
]

function isoDate(date: Date): string {
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000)
  return local.toISOString().slice(0, 10)
}

/** Período, universo (real × simulado), plano e origem — todos na URL. */
export function PeriodFilterBar({
  filters,
  update,
  plans = [],
  withOrigin = true,
  children,
}: {
  filters: PeriodFilters & { periodo?: string }
  update(changes: Record<string, string>): void
  plans?: { code: string; name: string }[]
  withOrigin?: boolean
  children?: ReactNode
}) {
  const mode = filters.periodo ?? (filters.de || filters.ate ? 'custom' : '30')

  function applyPreset(value: string) {
    if (value === 'custom') {
      update({ periodo: 'custom' })
      return
    }
    const from = new Date()
    from.setDate(from.getDate() - (Number(value) - 1))
    // 30 dias é o padrão do servidor: sem parâmetros na URL.
    update(
      value === '30'
        ? { periodo: '', de: '', ate: '' }
        : { periodo: value, de: isoDate(from), ate: '' },
    )
  }

  return (
    <Card title="Filtros" titleId="period-filters-title">
      <div className={styles.filterGrid}>
        <SelectField label="Período" options={PRESETS} value={mode} onChange={applyPreset} />
        {mode === 'custom' && (
          <>
            <TextField
              label="De"
              type="date"
              value={filters.de ?? ''}
              onChange={(event) => update({ de: event.target.value })}
            />
            <TextField
              label="Até"
              type="date"
              value={filters.ate ?? ''}
              onChange={(event) => update({ ate: event.target.value })}
            />
          </>
        )}
        {plans.length > 0 && (
          <SelectField
            label="Plano"
            options={[
              { value: '', label: 'Todos os planos' },
              ...plans.map((plan) => ({ value: plan.code, label: plan.name })),
            ]}
            value={filters.plano ?? ''}
            onChange={(value) => update({ plano: value })}
          />
        )}
        {withOrigin && (
          <SelectField
            label="Origem"
            options={[
              { value: '', label: 'Todas as origens' },
              { value: 'site', label: 'Página de vendas' },
              { value: 'app', label: 'Cadastro no app' },
            ]}
            value={filters.origem ?? ''}
            onChange={(value) => update({ origem: value })}
          />
        )}
        <SelectField
          label="Dados"
          options={[
            { value: '0', label: 'Reais' },
            { value: '1', label: 'Simulados (testes)' },
          ]}
          value={filters.simulados === '1' ? '1' : '0'}
          onChange={(value) => update({ simulados: value })}
        />
        {children}
      </div>
    </Card>
  )
}

/** Faixa que deixa explícito quando os números são de simulação. */
export function ScopeNotice({ simulated }: { simulated: boolean }) {
  return simulated ? (
    <Alert tone="warning" title="Dados simulados">
      Provedor de pagamento simulado: nenhum valor desta tela foi cobrado de verdade.
    </Alert>
  ) : null
}

export function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd>{children}</dd>
    </div>
  )
}

/** Observações comerciais (somente inclusão, com autor e data). */
export function NotesCard({
  targetType,
  targetId,
}: {
  targetType: 'account' | 'subscription'
  targetId: string
}) {
  const { admin } = useAdminSession()
  const { notify } = useToast()
  const [refresh, setRefresh] = useState(0)
  const loader = useCallback(
    (signal: AbortSignal) => fetchNotes(targetType, targetId, signal),
    [targetType, targetId],
  )
  const notes = useAdminResource(loader, refresh)
  const [body, setBody] = useState('')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)
  const canWrite = admin?.permissions.includes('write_notes') ?? false

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    try {
      await addNote(targetType, targetId, body)
      setBody('')
      notify('Observação registrada.')
      setRefresh((value) => value + 1)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="Observações da equipe" titleId={`notes-${targetId}`}>
      {notes.data && notes.data.length === 0 && <p className={styles.muted}>Nenhuma observação.</p>}
      {notes.data && notes.data.length > 0 && (
        <ol className={styles.timeline}>
          {notes.data.map((note) => (
            <li key={note.id}>
              <span className={styles.muted}>
                {note.author} · {formatDateTime(note.created_at)}
              </span>
              <span className={styles.preWrap}>{note.body}</span>
            </li>
          ))}
        </ol>
      )}
      {canWrite ? (
        <form className={styles.statusForm} onSubmit={submit} noValidate>
          <TextField
            label="Nova observação (não pode ser apagada)"
            value={body}
            maxLength={1000}
            error={error?.fieldError('body')}
            onChange={(event) => setBody(event.target.value)}
          />
          {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
          <Button type="submit" variant="ghost" loading={saving} disabled={body.trim().length < 3}>
            Registrar observação
          </Button>
        </form>
      ) : (
        <p className={styles.muted}>Seu papel permite apenas consulta.</p>
      )}
    </Card>
  )
}
