import { createContext, useCallback, useContext, type ReactNode } from 'react'
import { useApiResource, type ApiResource } from '../../lib/hooks/useApiResource'
import { fetchEvaluation, type EvaluationState } from './evaluationApi'

const EvaluationContext = createContext<ApiResource<EvaluationState> | null>(null)

/**
 * Situação do Programa de Avaliação para o menu e o aviso discreto. A
 * consulta é automática e por isso passiva: não renova o prazo de 30 minutos.
 */
export function EvaluationProvider({ children }: { children: ReactNode }) {
  const loader = useCallback(
    (signal: AbortSignal) => fetchEvaluation(signal, { passive: true }),
    [],
  )
  const resource = useApiResource(loader)

  return <EvaluationContext.Provider value={resource}>{children}</EvaluationContext.Provider>
}

export function useEvaluation(): ApiResource<EvaluationState> | null {
  return useContext(EvaluationContext)
}
