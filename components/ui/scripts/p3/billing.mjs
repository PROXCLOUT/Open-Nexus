// Playwright mocks and shot list for billing, customer billing, return page and sign-up (Phase 3). Screenshot script only.
const now = new Date()
const iso = (d) => new Date(now.getTime() + d * 86400000).toISOString()
const OP = ['billing.read', 'billing.manage', 'system.read', 'settings.read', 'help.read', 'subscription.read']
const OWNER = ['billing.read', 'billing.checkout', 'subscription.read', 'service.read', 'domain.read', 'backup.read', 'help.read', 'serviceplan.read']
let role = 'operator'
let returnPolls = 0

const connection = { state: 'ok', checkedAt: iso(0), accountName: 'Beispiel Hosting', livemode: false, webhookLastEventAt: iso(0), lastReconciledAt: iso(0) }
const billingFor = (status) => ({
  customerId: 'c1', providerLinked: true,
  subscriptions: [{
    subscriptionId: 's1', subscriptionName: 'Bäckerei Müller', planName: 'Business', status, interval: 'month', amount: 2900, currency: 'eur',
    nextInvoice: { date: iso(12), amount: 2900, currency: 'eur' }, pastDueSince: status === 'past_due' ? iso(-3) : null, graceEndsAt: status === 'past_due' ? iso(11) : null,
    suspendedForNonpayment: false, lastVerifiedAt: iso(0), lastVerifiedBy: 'webhook',
  }],
  paymentMethod: { brand: 'visa', last4: '4242', expMonth: 8, expYear: 2028, type: 'card' }, pendingCheckout: null,
})
let customerStatus = 'past_due'

export async function install(page) {
  await page.route('**/api/v1/me', async (r) => {
    if (r.request().method() !== 'GET') return r.continue()
    const caps = role === 'operator' ? OP : OWNER
    const memberships = role === 'operator'
      ? [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: caps }]
      : [{ scope: 'customer', id: 'c1', name: 'Müller GmbH', role: 'owner', capabilities: caps }]
    await r.fulfill({ json: { id: 'u1', email: 'x@example.test', name: 'Maria Müller', locale: 'de', capabilities: role === 'operator' ? caps : [], memberships, security: { mfaEnabled: true, passkeys: 0 } } })
  })
  await page.route('**/api/v1/overview', (r) => r.fulfill({ json: { audience: 'member', counts: {}, alerts: [], recentJobs: [] } }))
  await page.route('**/api/v1/system/billing', (r) => r.fulfill({ json: {
    enabled: true, provider: 'stripe', mode: 'test', publishableKey: 'pk_test_51Abc', secretKeySet: true, secretKeyHint: 'rk_test_…a1b2', webhookSecretSet: true, webhookUrl: 'https://panel.example.test/api/v1/billing/webhooks/stripe',
    currency: 'eur', taxMode: 'provider_automatic', pricesIncludeTax: true, graceDays: 14, reminderDays: [0, 3, 7, 10], graceEndingNoticeDays: 3, reconcileIntervalMinutes: 60, connection, version: 3,
  } }))
  await page.route('**/api/v1/billing/overview', (r) => r.fulfill({ json: {
    currency: 'eur', mrr: { amount: 128700, asOf: iso(0) }, counts: { trial: 3, active: 41, pastDue: 2, unpaid: 0, canceled: 4, suspendedForNonpayment: 0, graceEnding: 1 }, openMismatches: 1, connection,
  } }))
  await page.route('**/api/v1/system/billing/prices', (r) => r.fulfill({ json: { items: [
    { planId: 'p1', planName: 'Business', prices: [{ interval: 'month', providerPriceId: 'price_1Abc', amount: 2900, currency: 'eur', trialDays: 14, status: 'ok', syncedAt: iso(0) }, { interval: 'year', providerPriceId: 'price_1Abd', amount: 29000, currency: 'eur', status: 'archived', syncedAt: iso(0) }] },
    { planId: 'p2', planName: 'Starter', prices: [] },
  ] } }))
  await page.route('**/api/v1/system/billing/webhook-events?**', (r) => r.fulfill({ json: { total: 4, page: 1, perPage: 25, items: [
    { id: 'evt_1Aa', type: 'invoice.paid', receivedAt: iso(0), processedAt: iso(0), status: 'processed' },
    { id: 'evt_1Ab', type: 'invoice.payment_failed', receivedAt: iso(-1), processedAt: iso(-1), status: 'processed' },
    { id: 'evt_1Ab', type: 'invoice.payment_failed', receivedAt: iso(-1), status: 'duplicate' },
    { id: 'evt_1Ac', type: 'customer.subscription.updated', receivedAt: iso(-2), status: 'out_of_order' },
  ] } }))
  await page.route('**/api/v1/customers/c1/billing', (r) => r.fulfill({ json: billingFor(customerStatus) }))
  await page.route('**/api/v1/customers/c1/billing/refresh', (r) => {
    returnPolls++
    const paid = returnPolls > 2
    r.fulfill({ json: paid ? billingFor('active') : { ...billingFor('none'), pendingCheckout: { checkoutId: 'k1', planId: 'p1', status: 'awaiting_confirmation', expiresAt: iso(1) } } })
  })
  await page.route('**/api/v1/customers/c1/invoices?**', (r) => r.fulfill({ json: { total: 3, page: 1, perPage: 12, items: [
    { id: 'in_1', number: 'ON-2026-0031', status: 'open', total: 2900, tax: 463, subtotal: 2437, amountDue: 2900, currency: 'eur', issuedAt: iso(-3), pdfUrl: 'https://pay.example.test/in_1.pdf' },
    { id: 'in_2', number: 'ON-2026-0020', status: 'paid', total: 2900, currency: 'eur', issuedAt: iso(-33), paidAt: iso(-33), pdfUrl: 'https://pay.example.test/in_2.pdf' },
    { id: 'in_3', number: 'ON-2026-0009', status: 'paid', total: 2900, currency: 'eur', issuedAt: iso(-63), paidAt: iso(-63) },
  ] } }))
  await page.route('**/api/v1/plans?**', (r) => r.fulfill({ json: { total: 2, page: 1, perPage: 100, items: [{ id: 'p1', name: 'Business' }, { id: 'p2', name: 'Starter' }] } }))
  await page.route('**/api/v1/signup/plans', (r) => r.fulfill({ json: { termsUrl: 'https://example.test/agb', privacyUrl: 'https://example.test/datenschutz', items: [
    { planId: 'p2', name: 'Starter', description: 'Für die erste Website', limits: { cpu: 1, memoryMB: 1024, diskGB: 10, maxServices: 3, maxDomains: 3, maxDatabases: 1 }, prices: [{ interval: 'month', amount: 900, currency: 'eur', taxIncluded: true }, { interval: 'year', amount: 9000, currency: 'eur', taxIncluded: true }] },
    { planId: 'p1', name: 'Business', description: 'Für Shops und mehrere Seiten', limits: { cpu: 2, memoryMB: 2048, diskGB: 40, maxServices: 10, maxDomains: 10, maxDatabases: 5 }, prices: [{ interval: 'month', amount: 2900, currency: 'eur', trialDays: 14, taxIncluded: true }, { interval: 'year', amount: 29000, currency: 'eur', taxIncluded: true }] },
  ] } }))
  await page.route('**/api/v1/signup/tok123', (r) => r.fulfill({ json: { status: 'provisioning', updatedAt: iso(0) } }))
  await page.route('**/api/v1/signup/verify', (r) => r.fulfill({ json: { checkoutUrl: 'https://checkout.example.test/c/pay/cs_test', statusToken: 'tok123', expiresAt: iso(1) } }))
}

const asOperator = async () => { role = 'operator' }
const asOwner = async () => { role = 'owner' }

export const shots = [
  { name: 'billing-op-overview', path: '/billing', async before(page) { await asOperator(); await page.waitForTimeout(1200) } },
  { name: 'billing-op-settings', path: '/billing?tab=settings', async before(page) { await page.waitForTimeout(1200) } },
  { name: 'billing-op-prices', path: '/billing?tab=prices', async before(page) { await page.waitForTimeout(1200) } },
  { name: 'billing-op-events', path: '/billing?tab=events', async before(page) { await page.waitForTimeout(1200) } },
  { name: 'billing-customer-past-due', path: '/billing', async before(page) { await asOwner(); customerStatus = 'past_due'; await page.reload(); await page.waitForTimeout(1400) } },
  { name: 'billing-return', path: '/billing/return?success=1&session_id=cs_test_fake', async before(page) { returnPolls = 0; await page.waitForTimeout(1500) } },
  { name: 'signup-plans', path: '/signup', async before(page) { await page.waitForTimeout(1200) } },
  { name: 'signup-verify', path: '/signup/verify?token=abc', async before(page) { await page.waitForTimeout(1200) } },
  { name: 'signup-status', path: '/signup/tok123', async before(page) { await page.waitForTimeout(1500) } },
]
