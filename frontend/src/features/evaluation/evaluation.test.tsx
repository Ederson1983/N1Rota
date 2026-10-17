import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui/toast/ToastProvider'
import { EvaluationProvider } from './EvaluationContext'
import { EvaluationPage } from './EvaluationPage'
import type { EvaluationState } from './evaluationApi'

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const ACTIVE: EvaluationState = {
  grant: {
    status: 'active',
    days: 30,
    starts_at: '2026-10-20T12:00:00+00:00',
    ends_at: '2026-11-19T12:00:00+00:00',
    ended_at: null,
    days_remaining: 12,
  },
  feedback: null,
  versions: 0,
  can_submit: true,
  feedback_until: '2026-11-26T12:00:00+00:00',
  access_enforced: true,
}

function mockApi(state: EvaluationState) {
  const calls: { method: string; url: string; body: unknown; headers: Record<string, string> }[] =
    []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      const method = init?.method ?? 'GET'
      if (url.startsWith('/sanctum/csrf-cookie')) return Promise.resolve(new Response(null))
      calls.push({
        method,
        url,
        body: init?.body ? JSON.parse(String(init.body)) : undefined,
        headers: (init?.headers ?? {}) as Record<string, string>,
      })
      if (url === '/api/v1/evaluation') return Promise.resolve(json(200, { data: state }))
      if (method === 'POST' && url === '/api/v1/evaluation/feedback') {
        return Promise.resolve(json(201, { data: { ...state, versions: 1 } }))
      }
      return Promise.resolve(
        json(404, { error: { code: 'not_found', message: 'x', correlation_id: 'c' } }),
      )
    }),
  )
  return calls
}

function renderPage() {
  return render(
    <MemoryRouter>
      <ToastProvider>
        <EvaluationProvider>
          <EvaluationPage />
        </EvaluationProvider>
      </ToastProvider>
    </MemoryRouter>,
  )
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('Avaliar o N1Rota', () => {
  it('participante vê dias restantes e envia a avaliação; a consulta não renova a sessão', async () => {
    const calls = mockApi(ACTIVE)
    const user = userEvent.setup()
    renderPage()

    expect(await screen.findByText(/12 dias restantes/)).toBeVisible()
    expect(screen.getByText(/não se renova nem vira assinatura/)).toBeVisible()
    const submit = screen.getByRole('button', { name: 'Enviar avaliação' })
    expect(submit).toBeDisabled()

    await user.click(screen.getAllByLabelText('4 de 5 estrelas')[0])
    await user.click(screen.getAllByLabelText('5 de 5 estrelas')[1])
    await user.click(screen.getByLabelText('Parcialmente'))
    await user.type(screen.getByPlaceholderText('O que poderia melhorar'), 'Exportar planilha')
    await user.click(submit)

    await vi.waitFor(() =>
      expect(calls.find((call) => call.method === 'POST')?.body).toEqual({
        overall: 4,
        ease: 5,
        features: 'partial',
        difficulties: '',
        suggestions: 'Exportar planilha',
        comment: '',
      }),
    )
    const lookup = calls.find((call) => call.url === '/api/v1/evaluation')
    expect(lookup?.headers['X-N1Rota-Passive']).toBe('1')
  })

  it('quem não participa vê como participar, sem formulário', async () => {
    mockApi({
      grant: null,
      feedback: null,
      versions: 0,
      can_submit: false,
      feedback_until: null,
      access_enforced: false,
    })
    renderPage()

    expect(await screen.findByText(/participantes do Programa de Avaliação/)).toBeVisible()
    expect(screen.queryByRole('button', { name: 'Enviar avaliação' })).toBeNull()
  })

  it('após o fim e da janela final, o envio fica fechado e o acesso não volta', async () => {
    const grant = ACTIVE.grant
    if (grant === null) throw new Error('fixture sem concessão')
    mockApi({
      ...ACTIVE,
      grant: { ...grant, status: 'expired', ended_at: grant.ends_at, days_remaining: 0 },
      can_submit: false,
    })
    renderPage()

    expect(await screen.findByText(/Seu período de avaliação/)).toBeVisible()
    expect(screen.getByText(/O prazo para enviar avaliações terminou/)).toBeVisible()
    expect(screen.getByRole('link', { name: 'Assinatura' })).toHaveAttribute('href', '/assinatura')
    expect(screen.queryByRole('button', { name: 'Enviar avaliação' })).toBeNull()
  })

  it('com a cobrança desligada, não diz que o acesso termina nem manda assinar', async () => {
    const grant = ACTIVE.grant
    if (grant === null) throw new Error('fixture sem concessão')
    mockApi({ ...ACTIVE, access_enforced: false })
    const view = renderPage()
    expect(await screen.findByText(/Participação no Programa de Avaliação até/)).toBeVisible()
    expect(screen.queryByText(/Acesso completo/)).toBeNull()
    view.unmount()

    mockApi({
      ...ACTIVE,
      access_enforced: false,
      grant: { ...grant, status: 'expired', ended_at: grant.ends_at, days_remaining: 0 },
    })
    renderPage()
    expect(await screen.findByText(/Sua participação no Programa de Avaliação/)).toBeVisible()
    expect(screen.queryByText(/consultá-los e exportá-los/)).toBeNull()
    expect(screen.queryByRole('link', { name: 'Assinatura' })).toBeNull()
  })
})
