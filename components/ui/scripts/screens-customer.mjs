// Screenshots of the customer experience. Usage: node scripts/screens-customer.mjs [page] [light,dark] [m,d]
// Needs playwright (PW = its install dir) and a running dev UI on :5182 with the dev API.
import { createRequire } from 'node:module'
const { chromium } = createRequire((process.env.PW ?? '.') + '/')('playwright')
const out = process.env.OUT ?? '/tmp/ui-customer/'
const only = process.argv[2] || ''
const themes = (process.argv[3] || 'light,dark').split(',')
const sizes = (process.argv[4] || 'm,d').split(',').map((s) => (s === 'm' ? ['m', 390, 844] : ['d', 1440, 900]))
const pages = [['login', '/login'], ['overview', '/'], ['subs', '/subscriptions'], ['services', '/services'], ['newservice', '/services/new'], ['domains', '/domains'], ['backups', '/backups'], ['help', '/help'], ['ai', '/ai']]
const OWNER = ['customer.read', 'customer.update', 'customer.users.manage', 'serviceplan.read', 'subscription.read', 'subscription.create', 'subscription.update', 'subscription.members.manage', 'subscription.delete', 'service.read', 'domain.read', 'backup.read', 'automation.read', 'help.read', 'help.create', 'service.logs', 'service.control', 'service.deploy', 'service.manage', 'service.env.read', 'service.env.write', 'domain.manage', 'backup.manage', 'automation.manage', 'approval.decide', 'webhook.manage', 'ai.use', 'ai.usage.read', 'ai.keys.manage', 'ai.consent']
const extra = process.env.EXTRA ? JSON.parse(process.env.EXTRA) : []
const b = await chromium.launch()
for (const [tag, w, h] of sizes) for (const theme of themes) {
  const ctx = await b.newContext({ viewport: { width: w, height: h }, colorScheme: theme, locale: 'de-DE' })
  await ctx.addInitScript(() => { try { localStorage.setItem('nexus.simple', '1') } catch {} })
  const p = await ctx.newPage()
  // Dev API returns no capabilities for non-operators yet: simulate the owner role of the matrix (docs/architecture/control-plane.md).
  if (!process.env.NO_CAPS) await p.route('**/api/v1/me', async (r) => { if (r.request().method() !== 'GET') return r.continue(); const res = await r.fetch(); const j = await res.json(); j.capabilities = OWNER; await r.fulfill({ response: res, json: j }) })
  await p.goto('http://127.0.0.1:5182/login')
  await p.waitForTimeout(500)
  if (!only || only === 'login') await p.screenshot({ path: `${out}login-${tag}-${theme}.png`, fullPage: true })
  await p.fill('input[type=email]', 'kunde@example.test'); await p.fill('input[type=password]', 'kunde'); await p.click('button[type=submit]')
  await p.waitForTimeout(2500)
  for (const [name, url] of [...pages, ...extra]) {
    if (name === 'login' || (only && only !== name)) continue
    await p.goto('http://127.0.0.1:5182' + url); await p.waitForTimeout(2500)
    await p.screenshot({ path: `${out}${name}-${tag}-${theme}.png`, fullPage: true })
  }
  await ctx.close()
}
await b.close()
