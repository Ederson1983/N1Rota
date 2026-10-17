import { apiRequest } from '../../lib/api/http'

/** Programa de Avaliação do participante (backend: EvaluationController). */
export type EvaluationStatus = 'pending' | 'active' | 'expired' | 'revoked'
export type FeaturesAnswer = 'yes' | 'partial' | 'no'

export interface EvaluationFeedback {
  version: number
  overall: number
  ease: number
  features: FeaturesAnswer
  difficulties: string | null
  suggestions: string | null
  comment: string | null
  created_at: string | null
}

export interface EvaluationState {
  grant: {
    status: EvaluationStatus
    days: number
    starts_at: string
    ends_at: string
    ended_at: string | null
    days_remaining: number
  } | null
  feedback: EvaluationFeedback | null
  versions: number
  can_submit: boolean
  feedback_until: string | null
  /** Cobrança habilitada: só então o fim do período altera o acesso. */
  access_enforced: boolean
}

export interface FeedbackInput {
  overall: number
  ease: number
  features: FeaturesAnswer
  difficulties: string
  suggestions: string
  comment: string
}

/** Consulta automática (não renova o prazo de inatividade). */
export async function fetchEvaluation(
  signal?: AbortSignal,
  options: { passive?: boolean } = {},
): Promise<EvaluationState> {
  return (
    await apiRequest<{ data: EvaluationState }>('/evaluation', { signal, passive: options.passive })
  ).data
}

export async function submitFeedback(input: FeedbackInput): Promise<EvaluationState> {
  return (
    await apiRequest<{ data: EvaluationState }>('/evaluation/feedback', {
      method: 'POST',
      body: input,
    })
  ).data
}
