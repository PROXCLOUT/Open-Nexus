// Operator -> Kundenportal: Dialog und Banner. Der Banner entsteht aus einer simulierten Sitzung (sessionStorage + /me mit `impersonation`).
const session = (mode) => ({
  id: 'imp1', token: 'x', mode, startedAt: new Date().toISOString(), expiresAt: new Date(Date.now() + 27 * 60_000 + 41_000).toISOString(),
  reason: 'Ticket 4711: Domain wird nicht verbunden', operator: { id: 'op', name: 'Olga Operator' },
  target: { userId: 'u1', name: 'Maria Müller', email: 'maria@example.test', customerId: 'cust-1', customerName: 'Bäckerei Müller' },
})
let mode = 'view'
export async function install(page) {
  await page.route('**/api/v1/customers/*/users', (r) => r.fulfill({ json: { items: [
    { userId: 'u1', email: 'maria@example.test', name: 'Maria Müller', role: 'owner', status: 'active', createdAt: '2026-01-01T00:00:00Z' },
    { userId: 'u2', email: 'paul@example.test', name: 'Paul Redakteur', role: 'editor', status: 'active', createdAt: '2026-01-01T00:00:00Z' },
  ], total: 2, page: 1, perPage: 25 } }))
}
export const shots = [
  { name: 'dialog', path: '/customers', mobile: true, async act(page) {
    await page.getByRole('button', { name: 'Als Kunde ansehen' }).first().click()
    await page.getByLabel('Grund', { exact: false }).first().fill('Ticket 4711: Domain wird nicht verbunden')
    await page.waitForTimeout(600)
  } },
  { name: 'banner-view', path: '/', as: 'owner', mobile: true, async act(page) {
    mode = 'view'
    await page.evaluate((s) => sessionStorage.setItem('nexus.impersonation', JSON.stringify(s)), session('view'))
    await page.reload(); await page.waitForTimeout(1500)
  } },
  { name: 'banner-act', path: '/', as: 'owner', async act(page) {
    mode = 'act'
    await page.evaluate((s) => sessionStorage.setItem('nexus.impersonation', JSON.stringify(s)), session('act'))
    await page.reload(); await page.waitForTimeout(1500)
  } },
]
void mode
