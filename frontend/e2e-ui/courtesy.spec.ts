import { expect, test } from '@playwright/test'

test('licença gratuita: painel e assinatura sem transbordamento', async ({ page }, info) => {
  const grants = [
    {
      id: 'g1',
      user_id: 'u1',
      user_name: 'Ana',
      user_email: 'ana@example.com',
      kind: 'courtesy',
      months: 6,
      days: null,
      grant_reason: 'Participante inicial',
      status: 'active',
      starts_at: '2026-10-20T12:00:00Z',
      ends_at: '2027-04-20T12:00:00Z',
      granted_by: 'Gestor',
      revoked_at: null,
      revoked_by: null,
      revoke_reason: null,
      feedback_versions: 0,
    },
  ]
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url()).pathname
    const data = url.endsWith('/admin/me')
      ? {
          id: 'a1',
          name: 'Gestor',
          email: 'gestor@example.com',
          role: 'manager',
          role_label: 'Gestor',
          permissions: ['manage_evaluations'],
          can_manage_accounts: false,
          simulated_by_default: false,
        }
      : url.endsWith('/admin/evaluation')
        ? {
            slots: { max: 5, active: 0, available: 5 },
            access_enforced: true,
            grants,
            feedback: [],
          }
        : url.endsWith('/me')
          ? { id: 'u1', name: 'Ana', email: 'ana@example.com', email_verified: true }
          : url.endsWith('/tenant-context')
            ? {
                tenant: {
                  id: 't1',
                  display_name: 'Ana',
                  timezone: 'America/Sao_Paulo',
                  today: '2026-10-20',
                },
                membership: { role: 'owner' },
                profiles: [{ id: 'p1', profile_type: 'owner', status: 'active' }],
              }
            : url.endsWith('/billing/subscription')
              ? {
                  access: { level: 'full', reason: 'courtesy_active', enforced: true },
                  gateway: {
                    available: false,
                    simulated: false,
                    provider: null,
                    payment_methods: [],
                    requires_document: false,
                  },
                  subscription: null,
                  plans: [],
                  license: {
                    kind: 'courtesy',
                    status: 'active',
                    months: null,
                    starts_at: '2026-10-20T12:00:00Z',
                    ends_at: null,
                    ended_at: null,
                  },
                }
              : url.endsWith('/evaluation')
                ? { grant: null, feedback: null }
                : null
    await route.fulfill({ status: 200, json: { data } })
  })
  await page.goto('/admin/avaliacao')
  await expect(
    page.getByRole('heading', { name: 'Programa de Avaliação', exact: true }),
  ).toBeVisible()
  await page.getByRole('button', { name: 'Alterar prazo' }).click()
  await expect(page.getByText(/a partir do início original/)).toBeVisible()
  await expect(page.getByLabel('Novo prazo')).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  )
  await page.screenshot({ path: info.outputPath('painel-licenca.png'), fullPage: true })
  await page.goto('/assinatura')
  await expect(page.getByRole('heading', { name: 'Licença gratuita ativa' })).toBeVisible()
  await expect(page.getByText('Prazo indeterminado').first()).toBeVisible()
  await expect(page.getByRole('button', { name: /Contratar|Assinar/ })).toHaveCount(0)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  )
  await page.screenshot({ path: info.outputPath('assinatura-licenca.png'), fullPage: true })
})
