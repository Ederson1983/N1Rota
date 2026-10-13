import '@testing-library/jest-dom/vitest'
import { cleanup, configure } from '@testing-library/react'
import { afterEach } from 'vitest'

// Vários ambientes jsdom rodam em paralelo: 1 s (padrão) é pouco para os findBy* sob carga.
configure({ asyncUtilTimeout: 5000 })

afterEach(() => {
  cleanup()
})
