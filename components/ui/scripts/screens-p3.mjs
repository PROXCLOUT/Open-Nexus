// Phase-3 screenshots. The dev API still runs the old control plane, so every new endpoint is mocked here (never in app code).
// Each scripts/p3/<bereich>.mjs exports `shots` ([{name, path|url, as|role?: 'operator'|'owner', mobile?: true, act|before?: async (page) => …}]) and
// `install(page, role)` (page.route mocks). Every module runs in its own browser context so the mocks do not interfere.
// Usage: PW=<playwright dir> OUT=<dir> BASE=http://127.0.0.1:5184 [ONLY=security,settings] [THEME=light,dark] node scripts/screens-p3.mjs
import { createRequire } from 'node:module'
import { readdirSync, mkdirSync } from 'node:fs'
import { pathToFileURL, fileURLToPath } from 'node:url'
import { join, dirname } from 'node:path'

const { chromium } = createRequire((process.env.PW ?? '.') + '/')('playwright')
const out = process.env.OUT ?? '/tmp/ui-phase3'
const base = process.env.BASE ?? 'http://127.0.0.1:5184'
const themes = (process.env.THEME ?? 'light,dark').split(',')
const only = process.env.ONLY?.split(',')
const dir = join(dirname(fileURLToPath(import.meta.url)), 'p3')
mkdirSync(out, { recursive: true })

const OPERATOR = ['system.read', 'system.update', 'customer.create', 'customer.read', 'customer.update', 'customer.suspend', 'customer.delete', 'serviceplan.manage', 'serviceplan.read', 'node.manage', 'subscription.read', 'subscription.create', 'subscription.update', 'subscription.limits', 'subscription.suspend', 'subscription.delete', 'project.read', 'project.create', 'project.manage', 'project.move', 'project.delete', 'service.read', 'service.manage', 'service.control', 'service.deploy', 'service.logs', 'service.env.read', 'domain.read', 'domain.manage', 'backup.read', 'backup.manage', 'automation.read', 'automation.manage', 'ai.use', 'ai.manage', 'help.read', 'help.manage', 'help.create', 'security.read', 'security.manage', 'security.rules.manage', 'security.exceptions.manage', 'security.quarantine', 'security.quarantine.release', 'security.evidence.read', 'audit.manage', 'settings.read', 'settings.manage', 'billing.read', 'billing.manage', 'billing.checkout', 'software.read', 'software.update', 'software.policy.manage', 'extension.read', 'extension.manage', 'support.access.manage', 'webhook.manage']
const OWNER = ['subscription.read', 'project.read', 'project.create', 'project.manage', 'service.read', 'service.manage', 'service.control', 'service.deploy', 'service.env.read', 'domain.read', 'domain.manage', 'backup.read', 'backup.manage', 'help.read', 'help.create', 'ai.use', 'billing.read', 'billing.checkout', 'software.read', 'software.update', 'extension.read', 'extension.manage', 'support.access.manage', 'subscription.security.manage', 'subscription.members.manage', 'customer.read', 'customer.update']
const ME = {
  operator: { capabilities: OPERATOR, memberships: [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: [] }], security: { mfaEnabled: true, mfaRequired: true, passkeys: 1 } },
  owner: { capabilities: [], memberships: [{ scope: 'customer', id: 'cust-1', name: 'Bäckerei Müller', role: 'owner', capabilities: OWNER }], security: { mfaEnabled: false, mfaRequired: false, passkeys: 0 } },
}

const browser = await chromium.launch()
for (const f of readdirSync(dir).filter((x) => x.endsWith('.mjs'))) {
  const name = f.replace(/\.mjs$/, '')
  if (only && !only.includes(name)) continue
  const mod = await import(pathToFileURL(join(dir, f)).href)
  const shots = mod.shots ?? []
  const who = (s) => s.as ?? s.role ?? 'operator'
  for (const theme of themes) for (const role of ['operator', 'owner']) for (const mobile of [false, true]) {
    const list = shots.filter((s) => who(s) === role && (!mobile || s.mobile || shots.indexOf(s) < 2))
    if (!list.length) continue
    const ctx = await browser.newContext({ viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, colorScheme: theme, locale: 'de-DE' })
    const page = await ctx.newPage()
    await page.goto(base + '/login')
    await page.fill('input[type=email]', 'admin@example.test')
    await page.fill('input[type=password]', 'admin')
    await page.keyboard.press('Enter')
    await page.waitForTimeout(1200)
    await page.route('**/api/v1/me', async (r) => {
      if (r.request().method() !== 'GET') return r.fallback()
      const res = await r.fetch()
      await r.fulfill({ response: res, json: { ...(await res.json()), ...ME[role] } })
    })
    try { await mod.install?.(page, role) } catch (e) { console.error(name, 'install failed', e.message) }
    for (const s of list) {
      try {
        await page.goto(base + (s.path ?? s.url))
        await page.waitForTimeout(s.wait ?? 1500)
        await (s.act ?? s.before)?.(page)
        await page.screenshot({ path: `${out}/${name}-${s.name}-${role}-${mobile ? 'm' : 'd'}-${theme}.png`, fullPage: !!s.full })
      } catch (e) { console.error(name, s.name, e.message) }
    }
    await ctx.close()
  }
}
await browser.close()
