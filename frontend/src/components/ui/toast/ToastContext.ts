import { createContext, useContext } from 'react'

export type ToastTone = 'success' | 'error' | 'info'

export interface ToastApi {
  notify(message: string, tone?: ToastTone): void
}

export const ToastContext = createContext<ToastApi | null>(null)

export function useToast(): ToastApi {
  const toast = useContext(ToastContext)

  if (toast === null) {
    throw new Error('useToast deve ser usado dentro de <ToastProvider>.')
  }

  return toast
}
