// Screenshot-Hilfe für die visuelle Prüfung (Dev-Server auf :5181, API auf :8080).
// Aufruf: node scripts/screens.mjs <ausgabeverzeichnis> [prefix]   (ONLY=overview,servers einschränkt die Seiten)
import { chromium } from 'playwright'
import { mkdirSync } from 'node:fs'

const out = process.argv[2] ?? 'screens'
const tag = process.argv[3] ?? ''
const base = process.env.BASE ?? 'http://127.0.0.1:5181'
mkdirSync(out, { recursive: true })
const pages = { overview: '/', customers: '/customers', subscriptions: '/subscriptions', services: '/services', plans: '/plans', servers: '/system/nodes', updates: '/system/updates', audit: '/system/audit', ai: '/ai', automations: '/automations', help: '/help', settings: '/settings/notifications' }
// Detailseiten: Liste öffnen und den ersten Eintrag anklicken.
const details = { subdetail: '/subscriptions', servicedetail: '/services', customerdetail: '/customers', automationdetail: '/automations' }
const users = [['admin', 'admin@example.test', 'admin'], ['dev', 'dev@example.test', 'dev']]
const only = process.env.ONLY?.split(',')
const browser = await chromium.launch()
for (const [uname, email, pw] of users) {
  for (const scheme of ['light', 'dark']) {
    for (const [w, h, vp] of [[1440, 900, 'd'], [390, 844, 'm']]) {
      const ctx = await browser.newContext({ viewport: { width: w, height: h }, colorScheme: scheme })
      const page = await ctx.newPage()
      await page.goto(base + '/login')
      await page.fill('input[type=email]', email)
      await page.fill('input[type=password]', pw)
      await page.keyboard.press('Enter')
      await page.waitForTimeout(1200)
      for (const [name, path] of Object.entries(pages)) {
        if (only && !only.includes(name)) continue
        if (uname === 'dev' && !['overview', 'services'].includes(name)) continue
        await page.goto(base + path)
        await page.waitForTimeout(1500)
        await page.screenshot({ path: `${out}/${tag}${uname}-${name}-${vp}-${scheme}.png` })
      }
      for (const [name, path] of Object.entries(details)) {
        if (only && !only.includes(name)) continue
        if (uname === 'dev' && name !== 'servicedetail') continue
        await page.goto(base + path)
        await page.waitForTimeout(1500)
        await page.locator('main a.entity-link').first().click().catch(() => {})
        await page.waitForTimeout(1500)
        await page.screenshot({ path: `${out}/${tag}${uname}-${name}-${vp}-${scheme}.png` })
      }
      if (uname === 'admin' && (!only || only.includes('extras'))) {
        // Zusatzansichten: Server verbinden, Deployments, Abo-Einstellungen
        await page.goto(base + '/system/nodes')
        await page.waitForTimeout(1200)
        await page.getByRole('button', { name: /Server verbinden/ }).first().click().catch(() => {})
        await page.waitForTimeout(500)
        await page.screenshot({ path: `${out}/${tag}admin-joinwizard-${vp}-${scheme}.png` })
        await page.goto(base + '/services')
        await page.waitForTimeout(1200)
        await page.locator('main a.entity-link').first().click().catch(() => {})
        await page.waitForTimeout(800)
        await page.getByRole('tab', { name: /Deployments/ }).click().catch(() => {})
        await page.waitForTimeout(1200)
        await page.screenshot({ path: `${out}/${tag}admin-deployments-${vp}-${scheme}.png` })
        await page.goto(base + '/subscriptions')
        await page.waitForTimeout(1200)
        await page.locator('main a.entity-link').first().click().catch(() => {})
        await page.waitForTimeout(800)
        await page.getByRole('tab', { name: /Einstellungen/ }).click().catch(() => {})
        await page.waitForTimeout(1200)
        await page.screenshot({ path: `${out}/${tag}admin-subsettings-${vp}-${scheme}.png`, fullPage: true })
      }
      await ctx.close()
    }
  }
}
await browser.close()
