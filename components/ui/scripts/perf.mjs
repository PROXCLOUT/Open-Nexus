// Misst Startgröße und Renderzeit gegen `vite preview` (Port 5187) mit headless Chromium.
// Aufruf: npm run build && npx vite preview --port 5187 & node scripts/perf.mjs
import { chromium } from 'playwright-core'
import { gzipSync } from 'node:zlib'
import { homedir } from 'node:os'

const base = process.env.BASE ?? 'http://127.0.0.1:5187'
const exe = process.env.CHROMIUM ?? `${homedir()}/.cache/ms-playwright/chromium_headless_shell-1255/chrome-headless-shell-linux64/chrome-headless-shell`
const browser = await chromium.launch({ executablePath: exe })
const res = await fetch(`${base}/api/v1/auth/login`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ email: 'admin@example.test', password: 'admin' }) })
const { token } = await res.json()
const median = (a) => [...a].sort((x, y) => x - y)[Math.floor(a.length / 2)]

async function once(path, login) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await ctx.newPage()
  if (login) await page.addInitScript((t) => sessionStorage.setItem('nexus.token', t), token)
  let js = 0, jsGz = 0
  const files = new Set()
  page.on('response', async (r) => {
    try {
      if (!r.url().startsWith(base) || !r.url().endsWith('.js')) return
      const b = await r.body()
      js += b.length; jsGz += gzipSync(b).length; files.add(r.url())
    } catch { /* ignore */ }
  })
  await page.addInitScript(() => {
    window.__lcp = 0
    new PerformanceObserver((l) => { for (const e of l.getEntries()) window.__lcp = e.startTime }).observe({ type: 'largest-contentful-paint', buffered: true })
  })
  await page.goto(base + path, { waitUntil: 'load' })
  await page.waitForTimeout(2500) // the live-metrics stream (SSE) never goes idle
  const m = await page.evaluate(() => ({
    fcp: performance.getEntriesByName('first-contentful-paint')[0]?.startTime ?? 0,
    lcp: window.__lcp,
  }))
  await ctx.close()
  return { ...m, js, jsGz, n: files.size }
}

for (const [label, path, login] of [['login (kalt)', '/login', false], ['overview (angemeldet)', '/', true], ['docs', '/docs', true]]) {
  const runs = []
  for (let i = 0; i < 5; i++) runs.push(await once(path, login))
  const last = runs[runs.length - 1]
  console.log(`${label.padEnd(24)} FCP ${median(runs.map((r) => r.fcp)).toFixed(0)} ms  LCP ${median(runs.map((r) => r.lcp)).toFixed(0)} ms  JS ${(last.js / 1024).toFixed(0)} kB (gzip ${(last.jsGz / 1024).toFixed(0)} kB, ${last.n} Dateien)`)
}
await browser.close()
