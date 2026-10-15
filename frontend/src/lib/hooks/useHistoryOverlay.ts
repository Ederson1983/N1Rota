import { useCallback, useEffect, useLayoutEffect, useRef } from 'react'

/**
 * Gaveta/folha aberta ocupa uma entrada no histórico: o botão "voltar" do
 * celular (Android, gesto do iOS) fecha a sobreposição em vez de sair da
 * página. Fechar pelo X, pelo fundo ou pelo Esc devolve essa entrada.
 *
 * Links dentro da sobreposição devem navegar com `replace` e chamar
 * `close({ navigated: true })`: a entrada da gaveta vira a nova página e o
 * "voltar" seguinte leva à página anterior, não à gaveta.
 */
export function useHistoryOverlay(open: boolean, onClosed: () => void) {
  const pushed = useRef(false)
  const onClosedRef = useRef(onClosed)

  useLayoutEffect(() => {
    onClosedRef.current = onClosed
  }, [onClosed])

  useEffect(() => {
    if (!open) return

    window.history.pushState(
      { ...(window.history.state as object | null), n1rotaOverlay: true },
      '',
    )
    pushed.current = true

    const onPop = () => {
      pushed.current = false
      onClosedRef.current()
    }
    window.addEventListener('popstate', onPop)

    return () => window.removeEventListener('popstate', onPop)
  }, [open])

  return useCallback((options: { navigated?: boolean } = {}) => {
    const shouldGoBack = pushed.current && !options.navigated
    pushed.current = false
    onClosedRef.current()
    if (shouldGoBack) window.history.back()
  }, [])
}
