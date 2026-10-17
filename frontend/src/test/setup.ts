import '@testing-library/jest-dom/vitest'
import { cleanup, configure } from '@testing-library/react'
import { afterEach } from 'vitest'

// Vários ambientes jsdom rodam em paralelo: 1 s (padrão) é pouco para os findBy* sob carga.
configure({ asyncUtilTimeout: 5000 })

afterEach(() => {
  cleanup()
})

// O jsdom não implementa <dialog> modal: o suficiente para abrir e fechar nos testes.
if (typeof HTMLDialogElement !== 'undefined' && !HTMLDialogElement.prototype.showModal) {
  HTMLDialogElement.prototype.showModal = function showModal(this: HTMLDialogElement) {
    this.setAttribute('open', '')
  }
  HTMLDialogElement.prototype.close = function close(this: HTMLDialogElement) {
    this.removeAttribute('open')
    this.dispatchEvent(new Event('close'))
  }
}
