// WCAG 2.2 AA: prüft Text-, Status- und Steuerelement-Tokens in hellem und dunklem Thema (tokens.css).
// Aufruf: node scripts/contrast.mjs   (Exit 1 bei Verstößen)
import { readFileSync } from 'node:fs'

const css = readFileSync(new URL('../src/styles/tokens.css', import.meta.url), 'utf8')
const block = (re) => {
  const m = css.match(re)
  const out = {}
  for (const [, k, v] of m[1].matchAll(/--([\w-]+):\s*([^;]+);/g)) out[k] = v.trim()
  return out
}
const light = block(/^:root \{([\s\S]*?)^\}/m)
const dark = block(/^:root\[data-theme="dark"\] \{([\s\S]*?)^\}/m)

const parse = (c) => {
  const h = c.match(/^#([0-9a-f]{6})$/i)
  if (h) return [0, 2, 4].map((i) => parseInt(h[1].slice(i, i + 2), 16)).concat(1)
  const r = c.match(/^rgb\(\s*(\d+)\s+(\d+)\s+(\d+)\s*(?:\/\s*([\d.]+))?\)/)
  if (r) return [+r[1], +r[2], +r[3], r[4] === undefined ? 1 : +r[4]]
  return null
}
const over = (fg, bg) => fg.slice(0, 3).map((v, i) => v * fg[3] + bg[i] * (1 - fg[3]))
const lum = ([r, g, b]) => 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05) }

// [Vordergrund, Hintergrund, Mindestwert, Art]
const text = 4.5, ui = 3
const pairs = [
  ...['surface', 'surface-2', 'bg'].flatMap((bg) => ['text', 'text-2', 'text-3', 'accent', 'ok', 'warn', 'danger', 'info'].map((fg) => [fg, bg, text])),
  ['text-3', 'surface-3', text], ['text-2', 'surface-3', text],
  ['on-accent', 'accent-fill', text],
  ['accent', 'accent-soft', text],
  ['border-strong', 'surface', ui], ['border-strong', 'bg', ui],
  ['focus', 'surface', ui], ['focus', 'bg', ui], ['focus', 'surface-2', ui],
  ['accent-fill', 'surface', ui],
  // viz-warn (gelb) trägt nie allein: Beschriftung und Symbol begleiten jede Füllung, daher ausgenommen.
  ['viz-ok', 'surface', ui], ['viz-danger', 'surface', ui],
  ['series-1', 'surface', ui], ['series-2', 'surface', ui], ['series-3', 'surface', ui],
]

let bad = 0
for (const [name, t] of [['hell', light], ['dunkel', dark]]) {
  const get = (k) => {
    const v = parse(t[k] ?? light[k] ?? '')
    if (!v) throw new Error(`Token --${k} nicht lesbar: ${t[k]}`)
    return v
  }
  for (const [fg, bg, min] of pairs) {
    let b = get(bg)
    if (b[3] < 1) { const s = get('surface'); b = over(b, s).concat(1) } // halbtransparente Flächen liegen auf --surface
    const base = [b[0], b[1], b[2], 1]
    const f2 = get(fg)
    const r = ratio(over(f2, base).concat(1), base)
    if (r < min) { bad++; console.log(`${name.padEnd(6)} --${fg} auf --${bg}: ${r.toFixed(2)}:1 (mind. ${min}:1)`) }
  }
}
console.log(bad ? `${bad} Verstöße` : 'Alle Kontraste erfüllt (WCAG 2.2 AA)')
process.exit(bad ? 1 : 0)
