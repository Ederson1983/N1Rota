import { useCallback, useEffect, useState } from 'react'
import { ApiError } from '../api/ApiError'

export type Loader<T> = (signal: AbortSignal) => Promise<T>

interface Settled<T> {
  loader: Loader<T>
  revision: string
  data: T | null
  error: ApiError | null
}

export interface ApiResource<T> {
  data: T | null
  error: ApiError | null
  /** Primeira carga (ou troca de parâmetros): ainda não há dados válidos. */
  isLoading: boolean
  /** Recarga com os mesmos parâmetros: dados anteriores continuam visíveis. */
  isRefreshing: boolean
  reload(): void
}

/**
 * Carrega um recurso da API.
 *
 * - `loader` deve ser memorizado (useCallback). Quando muda (outro mês ou
 *   perfil), a requisição anterior é cancelada e o estado volta a "carregando".
 * - `invalidation` permite ao componente pai pedir recarga (ex.: após salvar)
 *   mantendo os dados atuais visíveis até a resposta chegar.
 */
export function useApiResource<T>(loader: Loader<T>, invalidation: number = 0): ApiResource<T> {
  const [version, setVersion] = useState(0)
  const [settled, setSettled] = useState<Settled<T> | null>(null)
  const revision = `${invalidation}:${version}`

  useEffect(() => {
    const controller = new AbortController()

    loader(controller.signal).then(
      (data) => setSettled({ loader, revision, data, error: null }),
      (error: unknown) => {
        if (controller.signal.aborted) return
        setSettled({
          loader,
          revision,
          data: null,
          error: error instanceof ApiError ? error : ApiError.network(),
        })
      },
    )

    return () => controller.abort()
  }, [loader, revision])

  const reload = useCallback(() => setVersion((current) => current + 1), [])

  const sameParameters = settled !== null && settled.loader === loader

  return {
    data: sameParameters ? settled.data : null,
    error: sameParameters ? settled.error : null,
    isLoading: !sameParameters,
    isRefreshing: sameParameters && settled.revision !== revision,
    reload,
  }
}
