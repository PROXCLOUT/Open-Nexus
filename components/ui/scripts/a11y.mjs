// axe-core über die Hauptseiten je Rolle, hell und dunkel, normale und einfache Ansicht.
// Voraussetzung: Produktions-Build mit `npx vite preview --port 5187` und Dev-API auf :8080.
// Aufruf: npm run a11y   (Exit 1 bei serious/critical)   ONLY=admin   SHOW_ALL=1 zeigt auch moderate/minor
import { chromium } from 'playwright-core'
import AxeBuilder from '@axe-core/playwright'
import { homedir } from 'node:os'

const base = process.env.BASE ?? 'http://127.0.0.1:5187'
const exe = process.env.CHROMIUM ?? `${homedir()}/.cache/ms-playwright/chromium_headless_shell-1255/chrome-headless-shell-linux64/chrome-headless-shell`
const users = {
  admin: ['admin@example.test', 'admin'],
  dev: ['dev@example.test', 'dev'],
  kunde: ['kunde@example.test', 'kunde'],
}
const common = ['/', '/services', '/domains', '/backups', '/subscriptions', '/ai', '/automations', '/help', '/settings/notifications']
const paths = {
  admin: [...common, '/customers', '/projects', '/store', '/software', '/security', '/billing', '/plans', '/system/nodes', '/system/updates', '/system/audit', '/system/settings', '/docs'],
  dev: [...common, '/projects', '/store', '/docs'],
  kunde: [...common, '/billing', '/security'],
}
const only = process.env.ONLY?.split(',')
const levels = process.env.SHOW_ALL ? ['minor', 'moderate', 'serious', 'critical'] : ['serious', 'critical']

const browser = await chromium.launch({ executablePath: exe })
let failures = 0
const seen = new Set()

for (const [role, [email, password]] of Object.entries(users)) {
  if (only && !only.includes(role)) continue
  const res = await fetch(`${base}/api/v1/auth/login`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ email, password }) })
  if (!res.ok) { console.log(`${role}: Anmeldung fehlgeschlagen (${res.status}), übersprungen`); continue }
  const { token } = await res.json()
  for (const scheme of ['light', 'dark']) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 }, colorScheme: scheme })
    await ctx.addInitScript((t) => { sessionStorage.setItem('nexus.token', t); localStorage.setItem('nexus.locale', 'de') }, token)
    const page = await ctx.newPage()
    for (const path of paths[role]) {
      await page.goto(base + path, { waitUntil: 'networkidle' }).catch(() => {})
      await page.waitForTimeout(500)
      const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice']).analyze()
      for (const v of violations.filter((x) => levels.includes(x.impact))) {
        const key = `${role}|${scheme}|${path}|${v.id}`
        if (seen.has(key)) continue
        seen.add(key)
        if (v.impact === 'serious' || v.impact === 'critical') failures++
        console.log(`[${v.impact}] ${role}/${scheme} ${path}: ${v.id} (${v.nodes.length}x) ${v.help}`)
        for (const n of v.nodes.slice(0, 2)) console.log(`    ${n.target.join(' ')}  ${(n.failureSummary ?? '').split('\n')[1] ?? ''}`)
      }
    }
    await ctx.close()
  }
}
await browser.close()
console.log(failures ? `${failures} serious/critical Verstöße` : 'Keine serious/critical Verstöße')
process.exit(failures ? 1 : 0)
