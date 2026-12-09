// Screenshots of Dateien / Editor / FTP-SFTP / Terminal with a complete mock layer (scripts/p3/files.mjs): no login and no backend needed.
// Usage: PW=<dir with playwright-core> OUT=<dir> BASE=http://127.0.0.1:5188 [EXE=<chrome-headless-shell>] [ONLY=dateien,sftp] [THEME=light,dark] node scripts/screens-files.mjs
import { createRequire } from 'node:module'
import { mkdirSync } from 'node:fs'
import { pathToFileURL, fileURLToPath } from 'node:url'
import { join, dirname } from 'node:path'

const { chromium } = createRequire((process.env.PW ?? '.') + '/')('playwright-core')
const mod = await import(pathToFileURL(join(dirname(fileURLToPath(import.meta.url)), 'p3', 'files.mjs')).href)
const out = process.env.OUT ?? '/tmp/ui-files'
const base = process.env.BASE ?? 'http://127.0.0.1:5188'
const only = process.env.ONLY?.split(',')
mkdirSync(out, { recursive: true })
const browser = await chromium.launch(process.env.EXE ? { executablePath: process.env.EXE } : {})
for (const theme of (process.env.THEME ?? 'dark').split(',')) for (const role of ['operator', 'owner']) for (const mobile of [false, true]) {
  const list = mod.shots.filter((s) => (s.as ?? 'operator') === role && (!mobile || s.mobile) && (!only || only.includes(s.name)))
  if (!list.length) continue
  const ctx = await browser.newContext({ viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, colorScheme: theme, locale: 'de-DE' })
  await ctx.addInitScript(() => { try { sessionStorage.setItem('nexus.token', 'demo') } catch { /* no storage */ } })
  const page = await ctx.newPage()
  page.on('pageerror', (e) => console.error('PAGEERROR', e.message))
  page.on('requestfailed', (r) => console.error('REQFAIL', r.url().slice(0, 120)))
  page.on('console', (m) => { if (m.type() === 'error' || m.type() === 'warning') console.error('CONSOLE', m.text().slice(0, 200)) })
  await mod.install(page, role)
  for (const s of list) {
    try {
      await page.goto(base + s.path)
      await page.waitForTimeout(s.wait ?? 1500)
      await s.act?.(page)
      await page.screenshot({ path: `${out}/${s.name}-${role}-${mobile ? 'm' : 'd'}-${theme}.png`, fullPage: !!s.full })
      console.log('ok', s.name, role, mobile ? 'mobile' : 'desktop')
    } catch (e) { console.error('FAIL', s.name, e.message.split('\n')[0]) }
  }
  await ctx.close()
}
await browser.close()
