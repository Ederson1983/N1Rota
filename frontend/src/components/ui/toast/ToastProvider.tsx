import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { Icon } from '../../icons/Icon'
import { ToastContext, type ToastApi, type ToastTone } from './ToastContext'
import styles from './Toast.module.css'

/** Mesmo tempo de exibição do toast do Rota Livre. */
const TOAST_DURATION_MS = 2500

interface ToastMessage {
  id: number
  message: string
  tone: ToastTone
}

export function ToastProvider({ children }: { children: ReactNode }) {
  const [toast, setToast] = useState<ToastMessage | null>(null)
  const sequence = useRef(0)

  const notify = useCallback((message: string, tone: ToastTone = 'success') => {
    sequence.current += 1
    setToast({ id: sequence.current, message, tone })
  }, [])

  useEffect(() => {
    if (toast === null) return
    const timer = window.setTimeout(() => setToast(null), TOAST_DURATION_MS)
    return () => window.clearTimeout(timer)
  }, [toast])

  const api = useMemo<ToastApi>(() => ({ notify }), [notify])

  return (
    <ToastContext.Provider value={api}>
      {children}
      <div className={styles.region} aria-live="polite" aria-atomic="true">
        {toast && (
          <div key={toast.id} className={`${styles.toast} ${styles[toast.tone]}`}>
            <Icon name={toast.tone === 'error' ? 'alert' : 'check'} />
            <span>{toast.message}</span>
          </div>
        )}
      </div>
    </ToastContext.Provider>
  )
}
