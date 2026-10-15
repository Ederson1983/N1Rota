import { useCallback, useEffect } from 'react'
import { useSearchParams } from 'react-router'
import { useApiResource } from '../../lib/hooks/useApiResource'
import type { PeriodFilters } from './commercialApi'
import { useAdminErrorHandler, useAdminSession } from './AdminSessionContext'

/** Recurso do painel: sessão expirada leva de volta ao login. */
export function useAdminResource<T>(
  loader: (signal: AbortSignal) => Promise<T>,
  refreshToken?: number,
) {
  const resource = useApiResource(loader, refreshToken)
  const onError = useAdminErrorHandler()

  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  return resource
}

/** Parâmetros da URL como filtros; "simulados" segue o padrão do ambiente quando ausente. */
export function useUrlFilters() {
  const [params, setParams] = useSearchParams()
  const { admin } = useAdminSession()
  const simulatedDefault = admin?.simulated_by_default ?? false

  const filters: PeriodFilters & Record<string, string | undefined> = {}
  params.forEach((value, name) => {
    filters[name] = value
  })
  if (filters.simulados === undefined) filters.simulados = simulatedDefault ? '1' : '0'

  const update = useCallback(
    (changes: Record<string, string>) => {
      const next = new URLSearchParams(params)
      for (const [name, value] of Object.entries(changes)) {
        if (value === '') next.delete(name)
        else next.set(name, value)
      }
      if (!('page' in changes)) next.delete('page')
      setParams(next)
    },
    [params, setParams],
  )

  return { filters, key: `${params.toString()}|${simulatedDefault}`, update }
}
