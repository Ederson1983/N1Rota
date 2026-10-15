import { useEffect, useRef } from 'react'

/**
 * Sincroniza um <dialog> nativo (showModal/close) com um estado React.
 * Com `onBackdrop`, um toque fora da caixa do diálogo (no fundo) o dispara;
 * o teclado continua com o Esc (evento cancel do próprio <dialog>).
 */
export function useModalDialog(open: boolean, onBackdrop?: () => void) {
  const ref = useRef<HTMLDialogElement>(null)
  const onBackdropRef = useRef(onBackdrop)

  useEffect(() => {
    onBackdropRef.current = onBackdrop
  }, [onBackdrop])

  useEffect(() => {
    const dialog = ref.current
    if (dialog === null) return
    if (open && !dialog.open) dialog.showModal()
    if (!open && dialog.open) dialog.close()
  }, [open])

  useEffect(() => {
    const dialog = ref.current
    if (dialog === null) return

    const onClick = (event: MouseEvent) => {
      if (event.target !== dialog) return
      const box = dialog.getBoundingClientRect()
      const inside =
        event.clientX >= box.left &&
        event.clientX <= box.right &&
        event.clientY >= box.top &&
        event.clientY <= box.bottom
      if (!inside) onBackdropRef.current?.()
    }
    dialog.addEventListener('click', onClick)

    return () => dialog.removeEventListener('click', onClick)
  }, [])

  return ref
}
