// Builds src/i18n/parts/<bereich>.{de,en,fr,es}.json from a pipe-separated source file.
// Usage: node scripts/i18n-part.mjs scripts/i18n/<bereich>.txt [...]
// Line format: key|de|en|fr|es   (`#` starts a comment line; messages must not contain `|` or `@`, vue-i18n reads them as syntax)
// Checks: exactly 5 columns, unique keys within the file and against base files, identical {parameters} in all languages.
import { readFileSync, writeFileSync, existsSync } from 'node:fs'
import { basename, join } from 'node:path'

const root = new URL('..', import.meta.url).pathname
const langs = ['de', 'en', 'fr', 'es']
const params = (s) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',')
const base = Object.fromEntries(langs.map((l) => [l, JSON.parse(readFileSync(join(root, 'src/i18n', `${l}.json`), 'utf8'))]))

let failed = false
for (const file of process.argv.slice(2)) {
  const area = basename(file, '.txt')
  const out = Object.fromEntries(langs.map((l) => [l, {}]))
  const lines = readFileSync(file, 'utf8').split('\n')
  lines.forEach((raw, i) => {
    const line = raw.trim()
    if (!line || line.startsWith('#')) return
    const cols = line.split('|').map((c) => c.trim())
    const where = `${file}:${i + 1}`
    if (cols.length !== 5) { console.error(`${where}: expected 5 columns, got ${cols.length}`); failed = true; return }
    const [key, ...texts] = cols
    if (texts.some((t) => !t)) { console.error(`${where}: empty text for ${key}`); failed = true; return }
    if (key in out.de) { console.error(`${where}: duplicate key ${key}`); failed = true; return }
    if (key in base.de) { console.error(`${where}: key ${key} exists in de.json`); failed = true; return }
    if (new Set(texts.map(params)).size !== 1) { console.error(`${where}: {parameters} differ for ${key}`); failed = true; return }
    if (texts.some((t) => t.includes('@'))) { console.error(`${where}: "@" in ${key}`); failed = true; return }
    langs.forEach((l, n) => { out[l][key] = texts[n] })
  })
  for (const l of langs) writeFileSync(join(root, 'src/i18n/parts', `${area}.${l}.json`), JSON.stringify(out[l], null, 2) + '\n')
  console.log(`${area}: ${Object.keys(out.de).length} keys`)
}
if (failed) process.exit(1)
void existsSync
