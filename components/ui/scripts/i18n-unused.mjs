// Findet i18n-Schlüssel (de), die nirgends im Code vorkommen. Dynamische Familien (job.type.*, events.*, …) bleiben erhalten:
// ein Schlüssel gilt als benutzt, wenn er als String vorkommt ODER ein Präfix bis zum letzten Punkt als Literal/Template-Anfang im Code steht.
// Achtung: Familien mit Server- oder berechneten Schlüsseln (settings.*, finding.*, error_state.*, *.tab.*, …) erscheinen als Fehlalarm;
// vor dem Löschen immer mit --only=<Regex> auf geprüfte Familien einschränken.
// Aufruf: node scripts/i18n-unused.mjs [--only=^common\.] [--delete]   (--delete entfernt die Schlüssel in allen Sprachen, Teildateien und scripts/i18n/*.txt)
import { readFileSync, writeFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'

const root = new URL('..', import.meta.url).pathname
const walk = (d) => readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p] })
const code = walk(join(root, 'src')).filter((f) => /\.(vue|ts)$/.test(f) && !f.includes('/tests/') && !f.endsWith('schema.d.ts')).map((f) => readFileSync(f, 'utf8')).join('\n')
// Serverseitige Schlüssel (alerts.*, problem codes, notifications) kommen aus der API, nicht aus dem Code.
const server = readFileSync(join(root, '../../contracts/openapi.yaml'), 'utf8') + readdirSync(join(root, '../../contracts')).filter((f) => f.endsWith('.md')).map((f) => readFileSync(join(root, '../../contracts', f), 'utf8')).join('\n')
const haystack = code + '\n' + server

const langs = ['de', 'en', 'fr', 'es']
const files = []
for (const l of langs) {
  files.push([join(root, 'src/i18n', `${l}.json`), l])
  for (const f of readdirSync(join(root, 'src/i18n/parts')).filter((x) => x.endsWith(`.${l}.json`))) files.push([join(root, 'src/i18n/parts', f), l])
}
const keys = []
for (const [f, l] of files) if (l === 'de') keys.push(...Object.keys(JSON.parse(readFileSync(f, 'utf8'))))

// Präfixe dynamischer Schlüssel: 'x.y.' + variable  /  `x.y.${…}`
const prefixes = new Set([...haystack.matchAll(/['"`]([\w.-]+)(?:\$\{|['"`]\s*\+)/g)].map((m) => m[1]).filter((p) => p.includes('.')))
const used = (k) => {
  if (haystack.includes(`'${k}'`) || haystack.includes(`"${k}"`) || haystack.includes(`\`${k}\``) || haystack.includes(k)) return true
  for (const p of prefixes) if (k.startsWith(p)) return true
  // Varianten (.simple) hängen am Basisschlüssel
  return k.endsWith('.simple') && used(k.slice(0, -7))
}
const only = process.argv.find((a) => a.startsWith('--only='))?.slice(7)
const unused = keys.filter((k) => !used(k) && (!only || new RegExp(only).test(k)))
console.log(`${keys.length} Schlüssel, ${unused.length} ungenutzt`)
for (const k of unused) console.log(k)

if (process.argv.includes('--delete') && unused.length) {
  const drop = new Set(unused)
  for (const [f] of files) {
    const o = JSON.parse(readFileSync(f, 'utf8'))
    for (const k of Object.keys(o)) if (drop.has(k)) delete o[k]
    writeFileSync(f, JSON.stringify(o, null, 2) + '\n')
  }
  for (const f of readdirSync(join(root, 'scripts/i18n')).filter((x) => x.endsWith('.txt'))) {
    const p = join(root, 'scripts/i18n', f)
    const lines = readFileSync(p, 'utf8').split('\n').filter((ln) => !drop.has(ln.split('|')[0].trim()))
    writeFileSync(p, lines.join('\n'))
  }
  console.log('entfernt')
}
