// Wizard steps of the customer flows (mutating calls are mocked, the dev DB stays untouched).
// Usage: PW=<playwright dir> OUT=<dir> node scripts/screens-customer-flows.mjs [light|dark] [m|d]
import { createRequire } from 'node:module'
const { chromium } = createRequire((process.env.PW ?? '.') + '/')('playwright')
const out = process.env.OUT ?? '/tmp/ui-customer/'
const theme = process.argv[2] || 'light'
const [tag, w, h] = process.argv[3] === 'd' ? ['d', 1440, 900] : ['m', 390, 844]
const OWNER = ['customer.read', 'subscription.read', 'service.read', 'domain.read', 'backup.read', 'help.read', 'help.create', 'service.control', 'service.manage', 'service.env.read', 'domain.manage', 'backup.manage', 'ai.use', 'ai.consent']
const b = await chromium.launch()
const ctx = await b.newContext({ viewport: { width: w, height: h }, colorScheme: theme, locale: 'de-DE' })
await ctx.addInitScript(() => { try { localStorage.setItem('nexus.simple', '1') } catch {} })
const p = await ctx.newPage()
const job = (status) => ({ id: 'jx', type: 'service.create', status, resource: { type: 'service', id: 'sx' }, attempts: 1, error: null, result: null, createdAt: new Date().toISOString(), finishedAt: null })
let jobStatus = 'running'
await p.route('**/api/v1/me', async (r) => { if (r.request().method() !== 'GET') return r.continue(); const res = await r.fetch(); const j = await res.json(); j.capabilities = OWNER; await r.fulfill({ response: res, json: j }) })
await p.route('**/api/v1/subscriptions/*/services', async (r) => { if (r.request().method() === 'POST') return r.fulfill({ status: 202, json: job('queued') }); return r.continue() })
await p.route('**/api/v1/jobs/jx', (r) => r.fulfill({ json: job(jobStatus) }))
const shot = async (n) => { await p.waitForTimeout(700); await p.screenshot({ path: `${out}${n}-${tag}-${theme}.png`, fullPage: true }) }
await p.goto('http://127.0.0.1:5182/login')
await p.fill('input[type=email]', 'kunde@example.test'); await p.fill('input[type=password]', 'kunde'); await p.click('button[type=submit]')
await p.waitForTimeout(1500)
// New website
await p.goto('http://127.0.0.1:5182/services/new'); await p.waitForTimeout(1500)
await p.getByRole('button', { name: 'Weiter' }).click()
await p.getByLabel('Name', { exact: false }).first().fill('Bäckerei Müller')
await shot('flow-new-2')
await p.getByRole('button', { name: 'Was ist das?' }).first().click()
await p.getByRole('button', { name: 'Jetzt anlegen' }).click()
await shot('flow-new-3-running')
jobStatus = 'succeeded'; await p.waitForTimeout(2500)
await shot('flow-new-3-done')
// Domain step 1 + 3
await p.goto('http://127.0.0.1:5182/domains?new=1'); await p.waitForTimeout(1500)
await p.getByRole('button', { name: 'Was ist das?' }).first().click()
await shot('flow-domain-1')
// Help step 2
await p.goto('http://127.0.0.1:5182/help'); await p.waitForTimeout(1500)
if (await p.getByRole('button', { name: 'Neue Anfrage' }).count()) await p.getByRole('button', { name: 'Neue Anfrage' }).click()
await p.getByRole('button', { name: 'Weiter' }).click()
await shot('flow-help-2')
await b.close()
