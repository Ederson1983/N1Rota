import { useEffect, useLayoutEffect, useRef } from 'react'
import { useLocation, useNavigationType } from 'react-router'

const positions = new Map<string, number>()

/**
 * Rolagem entre páginas (o BrowserRouter não restaura sozinho):
 * - nova página: começa do topo (ou na âncora, quando houver #);
 * - voltar/avançar: devolve a posição em que a página estava.
 */
export function ScrollManager() {
  const location = useLocation()
  const navigationType = useNavigationType()
  const previousKey = useRef(location.key)

  useEffect(() => {
    if ('scrollRestoration' in window.history) window.history.scrollRestoration = 'manual'
  }, [])

  useLayoutEffect(() => {
    if (previousKey.current !== location.key) {
      positions.set(previousKey.current, window.scrollY)
      previousKey.current = location.key
    }

    if (location.hash) return

    const saved = navigationType === 'POP' ? positions.get(location.key) : undefined
    window.scrollTo(0, saved ?? 0)
  }, [location.key, location.hash, navigationType])

  return null
}
