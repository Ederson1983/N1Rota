import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AppRoutes } from '../../app/App'
import { ToastProvider } from '../../components/ui/toast/ToastProvider'
import { SessionProvider } from '../session/SessionProvider'
import type { CourtesyRevocationRow } from './evaluationApi'

const row = {
  id: 'g1',
  user_id: 'u1',
  user_name: 'Ana',
  user_email: 'ana@example.com',
  kind: 'courtesy',
  months: 6,
  grant_reason: 'Participante inicial',
  days: null,
  status: 'active',
  starts_at: '2026-10-20T12:00:00Z',
  ends_at: '2027-04-20T12:00:00Z',
  granted_by: 'Gestor',
  revoked_at: null,
  revoked_by: null,
  revoke_reason: null,
  created_at: '2026-10-20T12:00:00Z',
  feedback_versions: 0,
}

function setup({
  permission = true,
  openSubscription = false,
  grants = [] as (typeof row)[],
  revocations = [] as CourtesyRevocationRow[],
} = {}) {
  const writes: { method: string; url: string; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      const method = init?.method ?? 'GET'
      const response = (data: unknown) =>
        Promise.resolve(
          new Response(JSON.stringify({ data }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          }),
        )
      if (url.startsWith('/sanctum/')) return Promise.resolve(new Response(null))
      if (method !== 'GET') {
        writes.push({ method, url, body: JSON.parse(String(init?.body)) })
        return response({ id: 'g1' })
      }
      if (url.endsWith('/admin/me'))
        return response({
          id: 'a1',
          name: 'Gestor',
          email: 'admin@example.com',
          role: 'manager',
          role_label: 'Gestor',
          permissions: permission ? ['manage_evaluations'] : [],
          can_manage_accounts: false,
          simulated_by_default: false,
        })
      if (url.includes('/evaluation/lookup'))
        return response({
          user_id: 'u1',
          name: 'Ana',
          email: 'ana@example.com',
          user_status: 'active',
          email_verified: true,
          subscription_status: openSubscription ? 'pending' : 'none',
          has_paid_access: false,
          has_open_subscription: openSubscription,
          current_grant: null,
          grants_count: 0,
        })
      if (url.endsWith('/admin/evaluation'))
        return response({
          slots: { max: 5, active: 5, available: 0 },
          access_enforced: true,
          grants,
          revocations,
          feedback: [],
        })
      return Promise.resolve(new Response('{}', { status: 401 }))
    }),
  )
  render(
    <MemoryRouter initialEntries={['/admin/avaliacao']}>
      <ToastProvider>
        <SessionProvider>
          <AppRoutes />
        </SessionProvider>
      </ToastProvider>
    </MemoryRouter>,
  )
  return { user: userEvent.setup(), writes }
}

afterEach(() => vi.unstubAllGlobals())

describe('licenças gratuitas no Programa de Avaliação', () => {
  it.each(['6', '12', 'indefinite'])(
    'concede prazo %s mesmo sem vaga experimental, exigindo justificativa',
    async (duration) => {
      const { user, writes } = setup()
      await user.type(await screen.findByLabelText('E-mail usado no cadastro'), 'ana@example.com')
      await user.click(screen.getByRole('button', { name: 'Localizar' }))
      await user.selectOptions(await screen.findByLabelText('Tipo de acesso'), 'courtesy')
      await user.selectOptions(screen.getByLabelText('Prazo da licença'), duration)
      expect(screen.getByRole('button', { name: 'Conceder licença gratuita' })).toBeDisabled()
      await user.type(
        screen.getByLabelText('Justificativa da licença (fica na auditoria)'),
        'Aprovação comercial',
      )
      await user.click(screen.getByRole('button', { name: 'Conceder licença gratuita' }))
      expect(await screen.findByText(/Não haverá cobrança nem conversão automática/)).toBeVisible()
      await user.click(screen.getByRole('button', { name: /^Conceder$/ }))
      await vi.waitFor(() =>
        expect(writes).toContainEqual({
          method: 'POST',
          url: '/api/v1/admin/evaluation/grants',
          body: {
            user_id: 'u1',
            kind: 'courtesy',
            months: duration === 'indefinite' ? null : Number(duration),
            reason: 'Aprovação comercial',
          },
        }),
      )
    },
  )

  it('impede concessão quando há contratação paga pendente', async () => {
    const { user } = setup({ openSubscription: true })
    await user.type(await screen.findByLabelText('E-mail usado no cadastro'), 'ana@example.com')
    await user.click(screen.getByRole('button', { name: 'Localizar' }))
    await user.selectOptions(await screen.findByLabelText('Tipo de acesso'), 'courtesy')
    expect(await screen.findByText(/contratação paga em aberto/)).toBeVisible()
    expect(screen.queryByRole('button', { name: 'Conceder licença gratuita' })).toBeNull()
    await user.selectOptions(screen.getByLabelText('Tipo de acesso'), 'evaluation')
    expect(screen.getByRole('button', { name: 'Conceder acesso de avaliação' })).toBeVisible()
    expect(screen.queryByText(/contratação paga em aberto/)).toBeNull()
  })

  it.each(['renew', 'change'] as const)(
    'envia %s com justificativa e esclarece contagem do prazo',
    async (mode) => {
      const { user, writes } = setup({ grants: [row] })
      await user.click(
        await screen.findByRole('button', { name: mode === 'renew' ? 'Renovar' : 'Alterar prazo' }),
      )
      expect(
        screen.getByText(
          mode === 'renew' ? /acrescenta o prazo ao término atual/ : /a partir do início original/,
        ),
      ).toBeVisible()
      await user.selectOptions(
        screen.getByLabelText('Novo prazo'),
        mode === 'renew' ? '12' : 'indefinite',
      )
      await user.type(
        screen.getByLabelText('Justificativa da alteração (fica na auditoria)'),
        'Prazo aprovado',
      )
      await user.click(screen.getByRole('button', { name: 'Confirmar alteração' }))
      await vi.waitFor(() =>
        expect(writes).toContainEqual({
          method: 'PUT',
          url: '/api/v1/admin/evaluation/grants/g1',
          body: { mode, months: mode === 'renew' ? 12 : null, reason: 'Prazo aprovado' },
        }),
      )
    },
  )

  it('papel de consulta não apresenta ações de gestão', async () => {
    setup({ permission: false, grants: [row] })
    await screen.findByText('Participante inicial', { exact: false })
    expect(screen.queryByRole('button', { name: 'Renovar' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Alterar prazo' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Revogar' })).toBeNull()
  })

  it('solicita aviso prévio de revogação com motivo obrigatório', async () => {
    const { user, writes } = setup({ grants: [row] })
    await user.click(await screen.findByRole('button', { name: /^Revogar$/ }))
    expect(screen.getByRole('button', { name: 'Solicitar aviso e revogação' })).toBeDisabled()
    expect(screen.getByText(/Os 7 dias começam somente após o envio confirmado/)).toBeVisible()
    await user.type(screen.getByLabelText('Motivo (fica na auditoria)'), 'Concessão encerrada')
    await user.click(screen.getByRole('button', { name: 'Solicitar aviso e revogação' }))
    await vi.waitFor(() =>
      expect(writes).toContainEqual({
        method: 'POST',
        url: '/api/v1/admin/evaluation/grants/g1/revoke',
        body: { reason: 'Concessão encerrada', mode: 'notice' },
      }),
    )
  })

  it.each(['fraud', 'abuse', 'security'] as const)(
    'exige seleção explícita da exceção %s para revogação imediata',
    async (exception) => {
      const { user, writes } = setup({ grants: [row] })
      await user.click(await screen.findByRole('button', { name: /^Revogar$/ }))
      await user.selectOptions(screen.getByLabelText('Forma de revogação'), 'immediate')
      await user.type(
        screen.getByLabelText('Motivo (fica na auditoria)'),
        'Ocorrência confirmada pela equipe',
      )
      expect(screen.getByRole('button', { name: 'Revogar acesso' })).toBeDisabled()
      await user.selectOptions(screen.getByLabelText('Hipótese de revogação imediata'), exception)
      await user.click(screen.getByRole('button', { name: 'Revogar acesso' }))
      await vi.waitFor(() =>
        expect(writes).toContainEqual({
          method: 'POST',
          url: '/api/v1/admin/evaluation/grants/g1/revoke',
          body: { reason: 'Ocorrência confirmada pela equipe', mode: 'immediate', exception },
        }),
      )
    },
  )

  it.each(['scheduled', 'failed'] as const)(
    'exibe estado %s e permite cancelar com justificativa',
    async (state) => {
      const { user, writes } = setup({
        grants: [row],
        revocations: [
          {
            id: 'r1',
            grant_id: 'g1',
            requested_by: 'a1',
            requested_by_name: 'Gestor',
            reason: 'Fim da parceria',
            exception: null,
            state,
            notification_status: state === 'failed' ? 'failed' : 'sent',
            notification_attempts: 1,
            notice_at: state === 'failed' ? null : '2026-10-20T12:00:00Z',
            effective_at: state === 'failed' ? null : '2026-10-27T12:00:00Z',
            created_at: '2026-10-20T12:00:00Z',
          },
        ],
      })
      await user.click(await screen.findByRole('button', { name: 'Cancelar revogação' }))
      expect(screen.queryByRole('button', { name: /^Revogar$/ })).toBeNull()
      expect(
        screen.getByRole('button', { name: 'Confirmar cancelamento da revogação' }),
      ).toBeDisabled()
      await user.type(screen.getByLabelText('Justificativa do cancelamento'), 'Parceria mantida')
      await user.click(screen.getByRole('button', { name: 'Confirmar cancelamento da revogação' }))
      await vi.waitFor(() =>
        expect(writes).toContainEqual({
          method: 'POST',
          url: '/api/v1/admin/evaluation/revocations/r1/cancel',
          body: { reason: 'Parceria mantida' },
        }),
      )
    },
  )
})
