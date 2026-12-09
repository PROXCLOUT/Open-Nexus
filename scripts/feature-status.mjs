#!/usr/bin/env node
// Erzeugt docs/feature-status.md deterministisch aus dem Code (Vertrag, Control Plane, nexusd, UI, CLI, Roadmap).
// Aufruf: node scripts/feature-status.mjs            (schreibt docs/feature-status.md)
//         node scripts/feature-status.mjs --stdout   (nur ausgeben)
// Nur lesend gegenüber dem Code; schreibt ausschließlich docs/feature-status.md.
import { readFileSync, readdirSync, statSync, writeFileSync, existsSync } from 'node:fs'
import { join, relative, dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { createRequire } from 'node:module'

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const P = (...a) => join(ROOT, ...a)
const read = (f) => readFileSync(f, 'utf8')

// ---------------------------------------------------------------------------
// Testläufe: werden von Hand nach einem Lauf eingetragen (das Skript startet keine Suiten).
// Stand: letzte dokumentierte Vollläufe (docs/status.md, Abschnitt 2): 2026-11-29 (PHPUnit, Vitest, nexusd); CLI zuletzt am 2026-11-24.
const TEST_RUNS = {
  date: '2026-11-29',
  suites: [
    { name: 'Control Plane (PHPUnit)', cmd: 'bin/phpunit', result: '1069 Tests (Lauf 2026-11-29, ca. 59 min; ein damals roter Test ist seither behoben)' },
    { name: 'UI (Vitest)', cmd: 'npx vitest run', result: '655 Tests grün (Lauf 2026-11-29)' },
    { name: 'nexusd (Go)', cmd: 'make -C components/nexusd test', result: 'go vet ohne Befund, Tests grün (Lauf 2026-11-29)' },
    { name: 'CLI (Go)', cmd: 'make -C components/cli test', result: 'go vet + 58 Go-Tests grün (inkl. Vertragsprüfung; Lauf 2026-11-24)' },
  ],
}

// ---------------------------------------------------------------------------
function walk(dir, pred, out = []) {
  if (!existsSync(dir)) return out
  for (const e of readdirSync(dir).sort()) {
    if (e === 'node_modules' || e === 'vendor' || e === 'var' || e === '.git') continue
    const f = join(dir, e)
    const s = statSync(f)
    if (s.isDirectory()) walk(f, pred, out)
    else if (pred(f)) out.push(f)
  }
  return out
}
const rel = (f) => relative(ROOT, f)

function loadYaml() {
  const candidates = [P('components/ui/node_modules/yaml'), P('components/control-plane/node_modules/yaml')]
  const req = createRequire(import.meta.url)
  for (const c of candidates) { try { return req(c) } catch { /* next */ } }
  try { return req('yaml') } catch { /* fall through */ }
  throw new Error('Paket "yaml" nicht gefunden: erst `npm ci` in components/ui ausführen.')
}

// ---------------------------------------------------------------------------
// 1. Vertrag
const YAML = loadYaml()
const spec = YAML.parse(read(P('contracts/openapi.yaml')))
const METHODS = ['get', 'post', 'put', 'patch', 'delete']
const ops = []
for (const [path, item] of Object.entries(spec.paths)) {
  for (const m of METHODS) {
    if (!item[m]) continue
    const o = item[m]
    const cap = o['x-capability'] ?? (Array.isArray(o.security) && o.security.length === 0 ? 'public' : 'authenticated')
    ops.push({ id: o.operationId, method: m.toUpperCase(), path, tag: (o.tags ?? ['?'])[0], summary: (o.summary ?? '').replace(/\s+/g, ' ').trim(), cap, prefix: (item.servers?.[0]?.url ?? '/api/v1') === '/' ? '' : '/api/v1' })
  }
}
const byId = new Map(ops.map((o) => [o.id, o]))
const tplRe = (tpl) => new RegExp('^' + tpl.split(/(\{[^}]+\})/).map((s) => (s.startsWith('{') ? '[^/]+' : s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))).join('') + '$')
for (const o of ops) o.re = tplRe(o.path)
const litCount = (tpl) => tpl.split('/').filter((s) => s && !s.startsWith('{')).length

// ---------------------------------------------------------------------------
// 2. Control Plane: Routen und Platzhalter
const cpSrc = walk(P('components/control-plane/src'), (f) => f.endsWith('.php'))
const routed = new Map() // operationId -> {file, placeholder}
for (const f of cpSrc) {
  const txt = read(f)
  const placeholder = rel(f).includes('/src/Placeholder/')
  for (const m of txt.matchAll(/#\[Op\(\s*'([A-Z]+)'\s*,\s*'([^']+)'\s*,\s*'([^']+)'/g)) {
    routed.set(m[3], { file: rel(f).replace('components/control-plane/src/', ''), placeholder, method: m[1], path: m[2] })
  }
}
for (const o of ops) {
  const r = routed.get(o.id)
  o.routedIn = r?.file ?? null
  o.implemented = !!r && !r.placeholder
  o.placeholder = !!r && r.placeholder
}

// ---------------------------------------------------------------------------
// 3. Tests der Control Plane: konkrete Pfade -> Vertragsoperationen
const testFiles = walk(P('components/control-plane/tests'), (f) => f.endsWith('Test.php'))
const nonPlaceholderTests = testFiles.filter((f) => !rel(f).endsWith('Contract/ContractTest.php'))

function parseStringExpr(src, i) {
  // Liest einen PHP-Ausdruck bis zum obersten Komma/Klammerende; gibt {parts, end} zurück. parts: string | {v: name}
  const parts = []
  let depth = 0
  let ok = true
  while (i < src.length) {
    const c = src[i]
    if (c === ' ' || c === '\n' || c === '\t' || c === '\r') { i++; continue }
    if (c === '.') { i++; continue }
    if (c === "'") {
      let s = ''; i++
      while (i < src.length && src[i] !== "'") { if (src[i] === '\\') i++; s += src[i]; i++ }
      i++; parts.push(s); continue
    }
    if (c === '"') {
      let s = ''; i++
      while (i < src.length && src[i] !== '"') {
        if (src[i] === '\\') { i += 2; continue }
        if (src[i] === '{' && src[i + 1] === '$') { let d = 1; i++; while (i < src.length && d) { i++; if (src[i] === '{') d++; if (src[i] === '}') d-- } i++; s += '\u0000'; continue }
        if (src[i] === '$') { i++; while (/[A-Za-z0-9_]/.test(src[i])) i++; s += '\u0000'; continue }
        s += src[i]; i++
      }
      i++; parts.push(s); continue
    }
    if (c === '$') {
      let j = i + 1
      while (/[A-Za-z0-9_]/.test(src[j])) j++
      let name = src.slice(i, j)
      if (name === '$this' && src.slice(j, j + 2) === '->') { let k = j + 2; while (/[A-Za-z0-9_]/.test(src[k])) k++; name = src.slice(i, k); j = k }
      // Suffixe: [..], ->x, (..)
      let complex = false
      while (j < src.length) {
        if (src[j] === '[' || src[j] === '(') { complex = true; const open = src[j]; const close = open === '[' ? ']' : ')'; let d = 0; do { if (src[j] === open) d++; if (src[j] === close) d--; j++ } while (d && j < src.length) }
        else if (src[j] === '-' && src[j + 1] === '>') { complex = true; j += 2; while (/[A-Za-z0-9_]/.test(src[j])) j++ }
        else break
      }
      parts.push(complex ? { v: null } : { v: name })
      i = j; continue
    }
    if (c === ',' || c === ')' || c === ';') break
    ok = false; i++ // unbekanntes Token: Ausdruck unsicher
    if (depth > 100) break
  }
  return { parts, end: i, ok }
}

function candidates(parts, assigns, depth = 0) {
  let acc = ['']
  for (const p of parts) {
    let opts
    if (typeof p === 'string') opts = [p.replaceAll('\u0000', '*')]
    else if (p.v && depth < 3 && assigns.has(p.v)) opts = assigns.get(p.v).flatMap((a) => candidates(a, assigns, depth + 1))
    else opts = ['*']
    if (!opts.length) opts = ['*']
    acc = acc.flatMap((a) => opts.map((o) => a + o)).slice(0, 200)
  }
  return acc
}

function fileAssignments(src) {
  const m = new Map()
  for (const a of src.matchAll(/(\$(?:this->)?[A-Za-z_][A-Za-z0-9_]*)\s*=\s*(?=['"$])/g)) {
    const { parts, end } = parseStringExpr(src, a.index + a[0].length)
    if (src[end] === ';' || src[end] === undefined) { if (!m.has(a[1])) m.set(a[1], []); m.get(a[1]).push(parts) }
  }
  for (const a of src.matchAll(/(?:private|protected|public)\s+(?:static\s+)?(?:\?)?string\s+\$([A-Za-z_]+)\s*=\s*(?=['"])/g)) {
    const { parts } = parseStringExpr(src, a.index + a[0].length)
    const k = '$this->' + a[1]
    if (!m.has(k)) m.set(k, []); m.get(k).push(parts)
  }
  return m
}

function matchOps(method, cand) {
  let path = cand.split('?')[0]
  if (!path.startsWith('/')) return []
  if (path.startsWith('/api/v1')) path = path.slice(7)
  if (path === '' ) return []
  const probe = path.replaceAll('*', 'X1')
  const hits = ops.filter((o) => o.method === method && o.re.test(probe))
  if (!hits.length) return []
  const best = Math.max(...hits.map((h) => litCount(h.path)))
  return hits.filter((h) => litCount(h.path) === best)
}

function testedOpsOf(files) {
  const set = new Map() // opId -> Set(files)
  for (const f of files) {
    const src = read(f)
    const assigns = fileAssignments(src)
    const calls = [...src.matchAll(/\b(?:api|rawApi|apiWithToken)\(\s*'(GET|POST|PUT|PATCH|DELETE)'\s*,\s*/g)].map((m) => ({ method: m[1], at: m.index + m[0].length }))
    calls.push(...[...src.matchAll(/\bitems\(\s*(?=['"$])/g)].map((m) => ({ method: 'GET', at: m.index + m[0].length })))
    calls.push(...[...src.matchAll(/->request\(\s*'(GET|POST|PUT|PATCH|DELETE)'\s*,\s*(?=['"])/g)].map((m) => ({ method: m[1], at: m.index + m[0].length })))
    for (const c of calls) {
      const { parts } = parseStringExpr(src, c.at)
      for (const cand of candidates(parts, assigns)) {
        for (const h of matchOps(c.method, cand)) {
          if (!set.has(h.id)) set.set(h.id, new Set())
          set.get(h.id).add(rel(f).replace('components/control-plane/tests/', ''))
        }
      }
    }
  }
  return set
}
const testedMap = testedOpsOf(nonPlaceholderTests)
const realFile = testFiles.find((f) => f.endsWith('Integration/RealNexusdTest.php'))
const realMap = realFile ? testedOpsOf([realFile]) : new Map()
for (const o of ops) {
  o.tested = o.implemented && testedMap.has(o.id)
  o.testFiles = o.tested ? [...testedMap.get(o.id)].sort() : []
  o.real = o.implemented && realMap.has(o.id)
}

// ---------------------------------------------------------------------------
// 4. nexusd
const nexusdOpsMd = read(P('contracts/nexusd-ops.md')).split('\n')
const contractNexusd = new Map() // op -> section
{
  let section = ''; let started = false; let inOpTable = false
  for (const line of nexusdOpsMd) {
    const h = line.match(/^#{2,3} (.+)/)
    if (h) { section = h[1]; if (/^Operationen/.test(h[1])) started = true; inOpTable = false }
    if (!started) continue
    if (/^\|\s*op\s*\|/.test(line)) { inOpTable = true; continue }
    if (inOpTable && !line.startsWith('|')) inOpTable = false
    if (inOpTable) {
      const first = line.split('|')[1] ?? ''
      for (const m of first.matchAll(/`([a-z_]+(?:\.[a-z_]+)+)`/g)) if (!contractNexusd.has(m[1])) contractNexusd.set(m[1], section)
    }
  }
}
const apiGo = read(P('components/nexusd/internal/api/api.go'))
const codeOps = new Map() // op -> runner
for (const m of apiGo.matchAll(/"([a-z_]+(?:\.[a-z_]+)+)":\s*bind\((b|h)\.([A-Za-z]+)\)/g)) codeOps.set(m[1], { runner: m[2] === 'h' ? 'handler' : 'backend', method: m[3] })

function goMethods(dir) {
  const out = new Map()
  for (const f of walk(dir, (x) => x.endsWith('.go') && !x.endsWith('_test.go'))) {
    const txt = read(f)
    const parts = txt.split(/\nfunc /)
    for (const part of parts.slice(1)) {
      const m = part.match(/^\((?:\w+\s+)?\*?\w+\)\s+([A-Z]\w*)\(/)
      if (m) out.set(m[1], /(?:notImplemented|unsupported)\(/.test(part.split('\n}\n')[0]) ? 'stub' : 'real')
    }
  }
  return out
}
const fakeM = goMethods(P('components/nexusd/internal/backend/fake'))
const incusM = goMethods(P('components/nexusd/internal/backend/incus'))
const goTestSrc = (dirs) => dirs.flatMap((d) => walk(P(d), (f) => f.endsWith('_test.go'))).map(read).join('\n')
const testSets = {
  fake: goTestSrc(['components/nexusd/internal/backend/fake']),
  incus: goTestSrc(['components/nexusd/internal/backend/incus']),
  api: goTestSrc(['components/nexusd/internal/api', 'components/nexusd/internal/ops']),
}
const goTestCount = walk(P('components/nexusd'), (f) => f.endsWith('_test.go')).map(read).join('\n').match(/^func (Test|Fuzz)\w+/gm)?.length ?? 0
const nexusdRows = []
for (const [op, section] of contractNexusd) {
  const code = codeOps.get(op)
  const row = { op, section, inCode: !!code, fake: '–', incus: '–', tests: [] }
  if (code) {
    if (code.runner === 'handler') { row.fake = 'Handler'; row.incus = 'Handler' }
    else {
      const st = (m, backendName) => { const s = m.get(code.method); if (s === 'real') return 'umgesetzt'; return backendName === 'fake' && !s ? 'nicht unterstützt' : (s === 'stub' ? 'Stub' : 'nicht umgesetzt') }
      row.fake = st(fakeM, 'fake'); row.incus = st(incusM, 'incus')
    }
    const re = new RegExp(`"${op.replaceAll('.', '\\.')}"`)
    const mre = code.runner === 'backend' ? new RegExp(`\\.${code.method}\\(`) : null
    if (re.test(testSets.api)) row.tests.push('API/Ops')
    if (re.test(testSets.fake) || (mre && mre.test(testSets.fake))) row.tests.push('Fake')
    if (re.test(testSets.incus) || (mre && mre.test(testSets.incus))) row.tests.push('Incus (Mock)')
  }
  nexusdRows.push(row)
}
const nexusdImplemented = nexusdRows.filter((r) => r.inCode).length

// ---------------------------------------------------------------------------
// 5. UI
const uiRouter = read(P('components/ui/src/router.ts'))
const uiRoutes = []
for (const line of uiRouter.split('\n')) {
  const m = line.match(/page\(\(\)\s*=>\s*import\('([^']+)'\),\s*(.*?),\s*'([^']*)'(?:,\s*[^)]*)?\)\s*,?\s*$/)
  if (m) {
    const title = (m[2].match(/title:\s*'([^']+)'/) ?? [])[1] ?? (m[2].startsWith('detailOf') ? '(Detail)' : '')
    const caps = (m[2].match(/capabilities:\s*\[([^\]]*)\]/) ?? [])[1] ?? (m[2].match(/\[([^\]]*)\]/) ?? [])[1] ?? ''
    uiRoutes.push({ path: '/' + m[3], file: m[1], title, caps: caps.replace(/'/g, '').trim() })
    continue
  }
  const s = line.match(/path:\s*'(\/[^']*)',\s*component:\s*\(\)\s*=>\s*import\('([^']+)'\)/)
  if (s) uiRoutes.push({ path: s[1], file: s[2], title: (line.match(/title:\s*'([^']+)'/) ?? [])[1] ?? '', caps: (line.match(/capabilities:\s*\[([^\]]*)\]/) ?? [])[1]?.replace(/'/g, '') ?? '' })
}
const uiSrcRoot = P('components/ui/src')
function resolveImport(from, spec) {
  let base
  if (spec.startsWith('@/')) base = join(uiSrcRoot, spec.slice(2))
  else if (spec.startsWith('.')) base = resolve(dirname(from), spec)
  else return null
  for (const c of [base, base + '.vue', base + '.ts', join(base, 'index.ts')]) if (existsSync(c) && statSync(c).isFile()) return c
  return null
}
const closureCache = new Map()
function uiClosure(file) {
  if (closureCache.has(file)) return closureCache.get(file)
  const seen = new Set(); const stack = [file]
  while (stack.length) {
    const f = stack.pop()
    if (seen.has(f)) continue
    seen.add(f)
    const txt = read(f)
    for (const m of txt.matchAll(/(?:from|import)\s*\(?\s*['"]([^'"]+)['"]/g)) {
      const r = resolveImport(f, m[1])
      if (!r) continue
      const rr = rel(r)
      if (!/components\/ui\/src\/(views|components\/(customer|domain)|composables)\//.test(rr)) continue
      if (/composables\/(useToasts|useDialogs|useShortcuts|usePrefs|useAuth|useTable|useSelection|useTabQuery|usePolling|useCrumbs|usePanZoom)/.test(rr)) continue
      stack.push(r)
    }
  }
  closureCache.set(file, [...seen])
  return [...seen]
}
function uiCalls(files) {
  const calls = new Map() // opId -> true
  let dynamic = 0
  for (const f of files) {
    const txt = read(f)
    for (const m of txt.matchAll(/\bapi\.(GET|POST|PUT|PATCH|DELETE)\(\s*(['"`])([^'"`]+)\2/g)) {
      const o = ops.find((x) => x.method === m[1] && x.path === m[3])
      if (o) calls.set(o.id, true)
    }
    dynamic += (txt.match(/\bapi\.(GET|POST|PUT|PATCH|DELETE)\(\s*[A-Za-z_]/g) ?? []).length
  }
  return { ids: [...calls.keys()], dynamic }
}
const uiOpMap = new Map() // opId -> Set(route paths)
for (const r of uiRoutes) {
  const file = resolveImport(uiSrcRoot + '/router.ts', r.file)
  if (!file) { r.status = 'unbekannt'; r.calls = []; continue }
  const { ids } = uiCalls(uiClosure(file))
  r.calls = ids
  const impl = ids.filter((i) => byId.get(i)?.implemented)
  r.nImpl = impl.length; r.nStub = ids.length - impl.length
  r.status = ids.length === 0 ? 'ohne API-Aufruf' : impl.length === 0 ? 'nur Platzhalter (501): „Bald verfügbar“/Demo' : r.nStub === 0 ? 'echte Daten' : `teils echt (${impl.length}), teils 501 (${r.nStub})`
  for (const i of ids) { if (!uiOpMap.has(i)) uiOpMap.set(i, new Set()); uiOpMap.get(i).add(r.path) }
}
const allUiCalls = new Set(uiRoutes.flatMap((r) => r.calls))
for (const o of ops) o.ui = allUiCalls.has(o.id)
const navSrc = read(P('components/ui/src/nav.ts'))
const nav = [...navSrc.matchAll(/\{ id: '([^']+)', to: '([^']+)'.*?label: '([^']+)', group: '([^']+)', capabilities: \[([^\]]*)\].*?tier: '([^']+)' \}/g)].map((m) => ({ id: m[1], to: m[2], label: m[3], group: m[4], caps: m[5].replace(/'/g, ''), tier: m[6] }))
const uiTestFiles = walk(P('components/ui/src'), (f) => /\.test\.ts$/.test(f))
const uiTestCount = uiTestFiles.map(read).join('\n').match(/^\s*(?:it|test)\(/gm)?.length ?? 0

// ---------------------------------------------------------------------------
// 6. CLI
const cliReadme = read(P('components/cli/README.md'))
const cliCmds = []
{
  let on = false
  for (const line of cliReadme.split('\n')) {
    if (/^## Befehle/.test(line)) on = true
    else if (/^## /.test(line)) on = false
    if (!on || !line.startsWith('|') || /^\|\s*(Befehl|---)/.test(line)) continue
    const cells = line.split('|').slice(1, -1).map((s) => s.trim())
    if (cells.length < 3) continue
    const cmd = cells[0].replace(/`/g, '').replace(/\\\|/g, '|')
    const apis = [...cells[2].matchAll(/`?(GET|POST|PUT|PATCH|DELETE)(?:\/[A-Z]+)*\s+(\/[^`,\s…]+)/g)].map((m) => ({ method: m[1], path: m[2] }))
    const known = apis.map((a) => ({ ...a, op: ops.find((o) => o.method === a.method && o.re.test(a.path.replace(/\{[^}]+\}/g, 'X1'))) }))
    cliCmds.push({ cmd, wirkung: cells[1], api: cells[2].replace(/`/g, ''), known })
  }
}
const cliOpIds = new Set(cliCmds.flatMap((c) => c.known.map((k) => k.op?.id).filter(Boolean)))
for (const o of ops) o.cli = cliOpIds.has(o.id)
const cliTestCount = walk(P('components/cli'), (f) => f.endsWith('_test.go')).map(read).join('\n').match(/^func Test\w+/gm)?.length ?? 0

// ---------------------------------------------------------------------------
// 7. Bereiche (Produktbereiche aus Tag + Pfad)
const AREAS = [
  { key: 'Anmeldung, MFA, Passkeys, Sitzungen, Tokens', host: false, nexusd: '–', test: (o) => o.tag === 'Auth' || o.tag === 'Me' },
  { key: 'Grundlagen: Übersicht, Suche, Jobs, Benachrichtigungen, Hilfeanfragen', host: false, nexusd: '–', test: (o) => ['Health', 'Overview', 'Search', 'Jobs', 'Notifications', 'Help'].includes(o.tag) },
  { key: 'Kunden & Abonnements (inkl. Servicepläne)', host: false, nexusd: '–', test: (o) => ['Customers', 'Plans', 'Subscriptions'].includes(o.tag) },
  { key: 'Projekte & Umgebungen', host: true, real: 'Projektzellen angelegt, Startverzeichnis, Standardseite bei leerer Website, Snapshots anlegen/wiederherstellen', nexusd: 'cell.*, route.*', test: (o) => ['Projects', 'Environments'].includes(o.tag) },
  { key: 'Services & Deployments (Websites, Apps, Datenbanken)', host: true, real: 'Website-Deploys (statisch, PHP), MariaDB inkl. Passwortwechsel, Contao-Vorlage installiert und erreichbar', nexusd: 'workload.*, database.*, build.run, compose.check', test: (o) => o.tag === 'Services' },
  { key: 'Domains', host: true, real: 'Cloudflare Tunnel, Edge-Route (p-edge), Server-Domain pipercode.dev, temporäre Adressen automatisch', nexusd: 'route.*, ingress.tunnel.*, edge.route.set', test: (o) => o.tag === 'Domains' },
  { key: 'DNS (Zonen, Anbieter, Einträge)', host: true, nexusd: 'dns.* (Fake und Incus-Mock)', test: (o) => o.tag === 'DNS' },
  { key: 'Zertifikate (Let\'s Encrypt, eigene)', host: true, nexusd: 'edge.cert.*, edge.acme.* (Incus-Mock)', test: (o) => o.tag === 'Certificates' },
  { key: 'Mail (Server, Domains, Postfächer, Spam)', host: true, nexusd: 'mail.webmail.* (Fake); übrige mail.* nur Vertrag', test: (o) => o.tag === 'Mail' },
  { key: 'Sicherungen & Wiederherstellen', host: true, nexusd: 'snapshot.*, cell.export/import', test: (o) => o.tag === 'Backups' },
  { key: 'Sicherungsziele & Richtlinien (restic, 3-2-1)', host: true, nexusd: 'backup.restic.*, backup.target.test (Fake)', test: (o) => o.tag === 'BackupTargets' },
  { key: 'Server (Nodes) & Zellen', host: true, real: 'Host-Setup, Edge-Zelle p-edge, Relay-Dienst, node.ports.set', nexusd: 'host.*, node.*, cell.*, platform.cell.*', test: (o) => o.tag === 'Servers' },
  { key: 'Sicherheit: Regeln, Befunde, Ausnahmen, Beweise', host: false, nexusd: '–', test: (o) => o.tag === 'Security' && !/quarantine|support-access|impersonat/i.test(o.path + o.id) },
  { key: 'Sicherheit: Quarantäne', host: true, nexusd: 'cell.quarantine/release, node.isolate', test: (o) => o.tag === 'Security' && /quarantine/i.test(o.path + o.id) },
  { key: 'Sicherheit: Support-Zugriff & „Als Kunde ansehen“', host: false, nexusd: '–', test: (o) => o.tag === 'Security' && /support-access|impersonat/i.test(o.path + o.id) },
  { key: 'Audit (manipulationssicheres Protokoll)', host: false, nexusd: 'Ereignisstrom', test: (o) => o.tag === 'Audit' },
  { key: 'Sicherheitsstack: WAF', host: true, nexusd: 'waf.config.set (Fake und Incus-Mock)', test: (o) => o.tag === 'WAF' },
  { key: 'Sicherheitsstack: Einbruchsabwehr (CrowdSec/Fail2Ban)', host: true, nexusd: 'ips.* (Incus-Mock, Fail2Ban in p-edge)', test: (o) => o.tag === 'IntrusionPrevention' },
  { key: 'Sicherheitsstack: Schadsoftware-Scan', host: true, real: 'Signatur-Update in p-scan', nexusd: 'malware.* (Fake und Incus-Mock)', test: (o) => o.tag === 'Malware' },
  { key: 'Sicherheitsstack: Schwachstellen (CVE)', host: false, nexusd: 'inventory.collect (nur Vertrag)', test: (o) => o.tag === 'Vulnerabilities' },
  { key: 'WordPress-Toolkit', host: true, nexusd: 'wp.* (Fake und Incus-Mock)', test: (o) => o.tag === 'WordPress' },
  { key: 'Updates & Wartung (Plattform)', host: true, nexusd: 'system.update.apply (Fake; Incus: Stub)', test: (o) => o.tag === 'System' },
  { key: 'Software-Update-Center (Bestand, Richtlinien)', host: true, nexusd: 'workload.*', test: (o) => o.tag === 'Software' },
  { key: 'Einstellungen (global, Branding)', host: false, nexusd: '–', test: (o) => o.tag === 'Settings' },
  { key: 'Massenaktionen', host: false, nexusd: '–', test: (o) => o.tag === 'Bulk' },
  { key: 'Abrechnung (Stripe-Connector, Selbstregistrierung)', host: false, nexusd: '–', test: (o) => o.tag === 'Billing' },
  { key: 'Integrationen & Dienstkonten', host: false, nexusd: '–', test: (o) => o.tag === 'Integrations' },
  { key: 'Webhooks (ausgehend/eingehend)', host: false, nexusd: '–', test: (o) => o.tag === 'Webhooks' },
  { key: 'Metriken (Verlauf, live)', host: true, real: 'metrics.sample', nexusd: 'metrics.sample', test: (o) => o.tag === 'Metrics' },
  { key: 'Monitoring & Alarmierung', host: true, nexusd: '–', test: (o) => o.tag === 'Monitoring' },
  { key: 'KI & Assistent (Anbieter, Zuweisung, Gateway, Diagnose)', host: false, nexusd: '–', test: (o) => ['Ai', 'AiAdmin', 'AiGateway'].includes(o.tag) },
  { key: 'Automatisierungen & Freigaben', host: false, nexusd: '–', test: (o) => o.tag === 'Automations' },
  { key: 'Store & Erweiterungen (App-Vorlagen)', host: true, nexusd: 'workload.deploy (catalog)', test: (o) => ['Store', 'Extensions'].includes(o.tag) },
  { key: 'Erweiterungsbibliothek (Pakete npm/apt, Quellen)', host: true, nexusd: 'package.* (nur Vertrag)', test: (o) => o.tag === 'StoreSources' },
  { key: 'Dateien, Terminal, SSH/SFTP, Laufzeiten', host: true, real: 'Dateimanager binär (hoch/runter, umbenennen, löschen mit Schutz-Snapshot), Web-Terminal über Relay, Cron', nexusd: 'files.*, terminal.open, ssh.* (Fake und Incus-Mock); runtime.install (nur Vertrag)', test: (o) => o.tag === 'Runtimes' },
]
for (const o of ops) { const a = AREAS.find((x) => x.test(o)); o.area = a ? a.key : '(nicht zugeordnet)' }
const unassigned = ops.filter((o) => o.area === '(nicht zugeordnet)')

const nCli = (list) => list.filter((o) => o.cli).length
function areaRow(a) {
  const list = ops.filter((o) => o.area === a.key)
  const total = list.length
  const impl = list.filter((o) => o.implemented)
  const tested = impl.filter((o) => o.tested)
  const real = impl.filter((o) => o.real)
  const ui = list.filter((o) => o.ui)
  const uiImpl = ui.filter((o) => o.implemented)
  let status
  if (impl.length === 0) status = '📝 im Vertrag geplant'
  else {
    const ratio = tested.length / impl.length
    if (ratio >= 0.8) status = a.host ? (a.real ? '🧪 simuliert, teils auf echtem Host geprüft' : '🧪 nur simuliert (Fake-Backend)') : '✅ umgesetzt + getestet'
    else status = a.host ? (a.real ? '🟡 umgesetzt, teils ungetestet; teils auf echtem Host geprüft' : '🟡 umgesetzt, teils ungetestet (nur simuliert)') : '🟡 umgesetzt, teils ungetestet'
    if (impl.length < total) status += ` (${impl.length}/${total})`
  }
  const layer = []
  layer.push(`API ${impl.length}/${total}`)
  layer.push(uiImpl.length ? `UI ✓ (${uiImpl.length})` : ui.length ? 'UI Demo/„Bald verfügbar“' : 'UI –')
  layer.push(`nexusd ${a.nexusd}`)
  layer.push(nCli(list) ? `CLI ✓ (${nCli(list)})` : 'CLI –')
  const notes = []
  if (impl.length) notes.push(`${tested.length} von ${impl.length} umgesetzten Operationen getestet`)
  else notes.push('noch kein Code: alle Operationen antworten 501')
  if (real.length) notes.push(`${real.length} mit echter nexusd (Fake-Backend)`)
  if (a.real) notes.push(`auf echtem Host geprüft: ${a.real}`)
  const miss = total - impl.length
  if (miss && impl.length) notes.push(`${miss} noch 501`)
  return { a, total, impl: impl.length, tested: tested.length, real: real.length, status, layer, notes: notes.join('; ') }
}
const areaRows = AREAS.map(areaRow)

// ---------------------------------------------------------------------------
// 8. Geplantes: Roadmap, Backlog, ADR, offene Entscheidungen, Konzept ohne Code
const codeDirs = ['components/control-plane/src', 'components/nexusd', 'components/ui/src', 'components/cli', 'scripts', 'components/os-image', 'components/connectors']
const codeText = codeDirs.flatMap((d) => walk(P(d), (f) => /\.(php|go|ts|vue|mjs|sh|json|yaml|yml)$/.test(f) && !/messages_|i18n|locales|schema\.d\.ts|feature-status\.mjs/.test(f))).map((f) => read(f).toLowerCase()).join('\n')
const hits = (kw) => (codeText.match(new RegExp(kw.toLowerCase().replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g')) ?? []).length
const osImageFiles = walk(P('components/os-image'), () => true).map(rel).filter((f) => !/README\.md$/.test(f))
const connectorFiles = walk(P('components/connectors'), () => true).map(rel).filter((f) => !/README\.md$/.test(f))
const hasMention = (kw) => hits(kw)
const CONCEPT = [
  ['OS-Image (Debian 13, mkosi, UKI)', 'Stufe 0', () => `Dateien außer README in components/os-image: ${osImageFiles.length}; Treffer „mkosi“ im Code: ${hits('mkosi')}`, 'docs/architecture/os-image.md'],
  ['A/B-Updates mit Rollback (systemd-sysupdate)', 'Stufe 0', () => `Treffer „sysupdate“ im Code: ${hits('sysupdate')}; nexusd-Op system.update.apply ist im Incus-Backend ein Stub`, 'ADR-0001'],
  ['dm-verity / unveränderliches Root-Dateisystem', 'Stufe 0', () => `Treffer „dm-verity“ im Code: ${hits('dm-verity')}`, 'Konzept Kap. 5'],
  ['TUF-artige signierte Update-Kanäle (stable/candidate/edge)', 'Stufe 0–1', () => `Treffer „tuf“ als Wort im Code: ${hits(' tuf')}; vorhanden ist ein Ed25519-signierter Feed (SignFeedCommand, UpdateChecker)`, 'contracts/update-feed.md'],
  ['sysext-Rollen / Erweiterungen als Systemabbilder', 'Stufe 1–4', () => `Treffer „sysext“ im Code: ${hits('sysext')}`, 'ADR-0015'],
  ['Dichte-Test mit 100 Zellen (Messbericht)', 'Stufe 0', () => 'Kein Messbericht im Repository; nichts lief auf echter Hardware', 'docs/roadmap/first-30-days.md'],
  ['Betrieb auf echtem Incus-Host (Host-Setup)', 'Stufe 0', () => 'Debian-13-Host mit Incus, nexusd-Dienst und Cloudflare Tunnel läuft; verifiziert sind Host-Setup, p-edge, Tunnel, Server-Domain, temporäre Adressen, Projektzellen, Website-Deploys, MariaDB, Contao, Dateimanager, Web-Terminal, Cron, Snapshots, metrics.sample und p-scan-Signaturen (siehe Kurzfazit). Übrige Pfade ohne Host-Lauf', 'ADR-0014'],
  ['Plesk-Importer / Migration', 'Stufe 4', () => `Treffer „plesk“ im Code: ${hits('plesk')}`, 'docs/migration'],
  ['VMs (Dedicated-Isolation als VM) und GPU-Nodes', 'Stufe 5', () => `Treffer „gpu“ im Code: ${hits('gpu')}`, 'Konzept Kap. 17'],
  ['MCP-Server', 'Stufe 4', () => `Treffer „mcp-server“ im Code: ${hits('mcp-server')}`, 'docs/api/README.md'],
  ['Terraform-Provider / nexus.yaml', 'Stufe 5', () => `Treffer „terraform“ im Code: ${hits('terraform')}`, 'docs/api/README.md'],
  ['KI Ebene C (KI als Kundenprodukt, GPU)', 'Stufe 5 (offen Nr. 7)', () => 'KI-Operationen im Vertrag, alle 501; kein Adapter-Code', 'ADR-0009'],
  ['Fachsystem-Connectoren (Clientportal, Invoice Ninja, Nextcloud, Plane)', 'Stufe 4', () => `Dateien außer README in components/connectors: ${connectorFiles.length}`, 'docs/product/connectors.md'],
  ['Multi-Node-Replikation, Failover', 'Stufe 5', () => 'Mehrere Nodes sind im Vertrag/Control Plane vorgesehen (Join-Token, Umzug); Replikation/Failover ohne Code', 'Konzept Kap. 17'],
  ['White-Label, Marktplatz', 'Stufe 5', () => 'Nur Branding-Einstellung (öffentlich); kein Marktplatz', 'Konzept Kap. 17'],
  ['Servicepläne veröffentlichen (Preis-Karten, Beta)', 'Backlog B1', () => 'Nicht in Entwicklung; die 4 Selbstregistrierungs-Operationen antworten 501', 'docs/roadmap/backlog.md'],
]
const stagesRows = read(P('docs/roadmap/stages.md')).split('\n').filter((l) => /^\|\s*\*\*\d/.test(l)).map((l) => l.split('|').slice(1, 4).map((s) => s.trim().replace(/\*\*/g, '')))
const openDecisions = read(P('docs/decisions/open-decisions.md')).split('\n').filter((l) => /^\|\s*\d+\s*\|/.test(l)).map((l) => { const c = l.split('|').slice(1, 4).map((s) => s.trim()); return { n: c[0], q: c[1].replace(/~~/g, ''), done: /~~/.test(c[1]), note: c[2] } })
const adrReadme = read(P('docs/decisions/README.md')).split('\n').filter((l) => /^\|\s*\[\d{4}\]/.test(l)).map((l) => { const c = l.split('|').slice(1, 4).map((s) => s.trim()); return { id: c[0].match(/\[(\d{4})\]/)[1], title: c[1], status: c[2] } })
const backlog = read(P('docs/roadmap/backlog.md')).split('\n').filter((l) => /^\|\s*B\d/.test(l)).map((l) => l.split('|').slice(1, 4).map((s) => s.trim().replace(/\*\*/g, '')))

// ---------------------------------------------------------------------------
// Zahlen
const total = ops.length
const impl = ops.filter((o) => o.implemented)
const tested = impl.filter((o) => o.tested)
const real = impl.filter((o) => o.real)
const planned = ops.filter((o) => !o.implemented)
const noRoute = ops.filter((o) => !routed.has(o.id))
const uiImplCalled = impl.filter((o) => o.ui)
const cpTestCount = nonPlaceholderTests.concat(testFiles.filter((f) => f.endsWith('ContractTest.php'))).map(read).join('\n').match(/public function test\w+/g)?.length ?? 0
const skipped = []
const date = process.env.FEATURE_STATUS_DATE ?? new Date().toISOString().slice(0, 10)

// ---------------------------------------------------------------------------
// Ausgabe
const md = []
const w = (s = '') => md.push(s)
const esc = (s) => String(s).replace(/\|/g, '\\|')
const mark = (b) => (b ? '✓' : '–')
const pct = (a, b) => (b ? Math.round((100 * a) / b) : 0)

w('# Feature-Status OpenNexus OS')
w()
w(`> Erzeugt am ${date} aus dem Stand von \`main\` mit \`node scripts/feature-status.mjs\`. Nicht von Hand ändern: Die Tabellen kommen aus dem Code (Vertrag, Control-Plane-Routen, PHPUnit-Tests, nexusd-Backends, UI-Router, CLI-README). Nur die Testlauf-Zeilen werden nach einem Lauf im Skript nachgetragen.`)
w()
w('## Kurzfazit')
w()
w('**Stand 2026-11-29 (aktueller Zustand des Testservers: docs/status.md): Ein echter Host läuft, der Kernpfad ist dort durchlaufen.** Seit 24./25. November gibt es einen echten Server: Debian 13 mit Incus, nexusd als systemd-Dienst, Cloudflare Tunnel, Panel unter panel.pipercode.dev. Auf diesem Host verifiziert sind (Abnahmeprotokoll `docs/qualitaet/host-e2e-2026-11-25.md`): Host-Setup, die Edge-Zelle `p-edge` mit Caddy, der Cloudflare Tunnel, die Server-Domain `pipercode.dev` mit automatisch ausgestellten temporären Adressen, Projektzellen, Website-Deploys (statisch, PHP) mit Startverzeichnis und Standardseite, MariaDB inkl. Passwortwechsel, die Contao-Vorlage, Dateimanager (auch binär), Web-Terminal über den Relay-Dienst, Cron, Snapshots anlegen/wiederherstellen, `metrics.sample` und das Signatur-Update in `p-scan`. **Noch rot auf dem Host:** SSH/SFTP (Gateway neu gebaut, ADR-0023, wartet auf Installation), PostgreSQL/Adminer und die phpMyAdmin-Anmeldung (Fix wartet auf Installation). **Noch nicht auf dem Host:** Mail-Zelle und Webmail, PowerDNS, externe Backups (restic), WAF/Coraza, WordPress, Panel-Produktionsinstallation `p-panel`, OS-Image.')
w()
w('Alles andere läuft weiterhin nur gegen das *Fake*-Backend von nexusd oder gegen den nachgebauten Incus-Mock. Der Dichte-Test mit 100 Zellen steht aus; es gibt keine Messung unter Last. Beim Host-Lauf gefundene und behobene Fehler (Auswahl): `br_netfilter` für die Adressfilter der Zellen; Caddy-Konfiguration nach `--resume`; Caddy-Admin-Socket nach nexusd-Neustart (`RuntimeDirectoryPreserve`); Schutzroute bei leerer Routenliste (Caddy 2.6); Tunnel-Ziel 127.0.0.1:18080; DNS-Abfragen von cloudflared an die Resolver des Hosts; CNAME-Ziel `<Tunnel-ID>.cfargotunnel.com`; cloudflared-Neustart ohne Warten; Server-Domains hinter dem Tunnel ohne Edge-Zertifikat.')
w()
w(planned.length === 0
  ? '**Alle Operationen des Vertrags sind umgesetzt** (keine antwortet 501). Die Selbstregistrierung ist seit 2026-12-06 entfernt (HP-10), nicht offen.'
  : `**Noch offen:** ${planned.length} Operationen antworten 501: ${planned.map((o) => '\`' + o.id + '\`').join(', ')}. Alle übrigen Operationen sind umgesetzt.`)
w()
w('| Kennzahl | Wert |')
w('|---|---|')
w(`| Operationen im API-Vertrag (\`contracts/openapi.yaml\`) | **${total}** |`)
w(`| davon umgesetzt in der Control Plane (nicht 501) | **${impl.length}** (${pct(impl.length, total)} %) |`)
w(`| davon getestet (PHPUnit fragt den Pfad an) | **${tested.length}** (${pct(tested.length, impl.length)} % der umgesetzten) |`)
w(`| davon mit echter nexusd getestet (\`RealNexusdTest\`, nexusd mit Fake-Backend als echter Prozess) | **${real.length}** |`)
w(`| im Vertrag geplant, antwortet 501 \`feature.not_available\` | **${planned.length}** |`)
w(`| nexusd-Operationen im Vertrag / im Code | ${contractNexusd.size} / ${nexusdImplemented} |`)
w(`| UI-Seiten (Routen) / davon mit echten Daten / nur Platzhalter oder Demo | ${uiRoutes.length} / ${uiRoutes.filter((r) => r.status === 'echte Daten' || r.status.startsWith('teils')).length} / ${uiRoutes.filter((r) => r.status.startsWith('nur Platzhalter')).length} |`)
w(`| CLI-Befehle (README) / davon gegen den aktuellen Vertrag auflösbar | ${cliCmds.length} / ${cliCmds.filter((c) => c.known.length && c.known.every((k) => k.op)).length} |`)
w()
w(`Testläufe auf \`main\` (${TEST_RUNS.date}):`)
w()
w('| Suite | Aufruf | Ergebnis |')
w('|---|---|---|')
for (const s of TEST_RUNS.suites) w(`| ${s.name} | \`${s.cmd}\` | ${s.result} |`)
w()
w(`Statisch gezählte Testfälle im Quelltext: Control Plane ${cpTestCount} Testmethoden, nexusd ${goTestCount} Go-Tests/Fuzz-Ziele, UI ${uiTestCount} \`it/test\`-Blöcke, CLI ${cliTestCount} Go-Tests.`)
w()
w('**Wie „getestet“ gezählt wird:** Eine Operation gilt als getestet, wenn ein PHPUnit-Test (außer `ContractTest`) ihren Pfad mit passender Methode anfragt. Tests, die nur die 501-Antwort prüfen, zählen nicht, weil 501-Operationen ohnehin nicht als umgesetzt gelten. Das Skript erkennt Pfade aus `api(...)`-Aufrufen inklusive zusammengesetzter Pfade; dynamisch aufgebaute Pfade können übersehen werden (dann wird eher zu wenig als zu viel gezählt). „Getestet“ heißt: der Pfad wird angesprochen und seine Antwort geprüft, nicht, dass jeder Fehlerfall abgedeckt ist.')
w()
w('## Statuslegende')
w()
w('| Symbol | Bedeutung |')
w('|---|---|')
w('| ✅ umgesetzt + getestet | Route in der Control Plane vorhanden (nicht 501), durch PHPUnit-Tests abgedeckt. Reine Logik in der Control Plane ohne Host-Zugriff. |')
w('| 🟡 umgesetzt, ungetestet | Route vorhanden, aber kein oder nur teilweiser automatischer Test. |')
w('| 🧪 nur simuliert (Fake-Backend) | Umgesetzt und getestet, **aber** die Wirkung auf den Server (Zellen, Dienste, Routen, Snapshots) läuft nur gegen das Fake-Backend von nexusd. Ausnahmen nennt die Notiz „auf echtem Host geprüft“. |')
w('| 📝 im Vertrag geplant | Operation steht im API-Vertrag und ist geroutet, antwortet aber 501 `feature.not_available`. Eine UI-Seite dazu zeigt „Bald verfügbar“ oder Demodaten und zählt **nicht** als umgesetzt. |')
w('| 🗺️ Konzept/Roadmap | Nur in Konzept, ADR oder Roadmap beschrieben, kein Code. |')
w()
w('Die Spalte „Ebenen“ nennt je Ebene den Stand: **API** = umgesetzte von allen Operationen des Bereichs; **UI** = ✓ wenn mindestens eine Seite eine umgesetzte Operation aufruft (Demo, wenn die Seite nur 501-Operationen aufruft); **nexusd** = die betroffenen nexusd-Operationen (siehe Anhang B); **CLI** = ✓ wenn ein CLI-Befehl eine Operation des Bereichs aus dem aktuellen Vertrag aufruft.')
w()
w('## Bereichstabelle')
w()
w('| Bereich / Feature | Status | Ebenen (API · UI · nexusd · CLI) | Hinweis |')
w('|---|---|---|---|')
for (const r of areaRows) w(`| ${esc(r.a.key)} | ${r.status} | ${r.layer.join(' · ')} | ${esc(r.notes)} |`)
w()
w('Weitere Bereiche ohne eigene API-Operationen:')
w()
w('| Bereich / Feature | Status | Ebenen | Hinweis |')
w('|---|---|---|---|')
const docsRoute = uiRoutes.find((r) => r.path.startsWith('/docs'))
const worldRoute = uiRoutes.find((r) => r.path === '/world')
w(`| Docs (Handbuch, ADRs, Verträge) | ✅ umgesetzt | UI ${docsRoute ? '✓ (/docs)' : '–'} · \`scripts/build-docs.mjs\` baut Index/Volltext | Ein Inhaltsprüfer der Stand-Kennzeichnung im Handbuch fehlt. |`)
w(`| Welt / Lagezentrale (Topologie, Live-Karte) | ✅ umgesetzt | UI ${worldRoute ? '✓ (/world)' : '–'}: ${worldRoute?.status ?? ''} | Jedes Widget nutzt echte Daten, sobald der Endpunkt antwortet; sonst „Daten folgen“ (501) oder, nur mit \`?demo=1\`, synthetische Daten. |`)
w(`| CLI \`nexus\` | ✅ umgesetzt + getestet | CLI: ${cliCmds.length} Befehle in der README, ${cliCmds.filter((c) => c.known.length && c.known.every((k) => k.op)).length} davon passen auf den aktuellen Vertrag | Die Befehlstabelle in \`internal/cli/spec.go\` wird in \`make test\` gegen \`openapi.yaml\` geprüft (operationId, Methode, Pfad); jede Anfrage der CLI-Tests löst auf den Vertrag auf. Passkey-Anmeldung und zweite Signatur gehen nur im Panel (siehe Anhang D). |`)
w(`| Plattform-Image (OS) | 🗺️ Konzept/Roadmap | – | Nur README in \`components/os-image\` (${osImageFiles.length} weitere Dateien). |`)
w(`| Fachsystem-Connectoren | 🗺️ Konzept/Roadmap | – | Nur README in \`components/connectors\` (${connectorFiles.length} weitere Dateien). |`)
w()

// Lücken
const gapAreas = areaRows.filter((r) => r.impl === 0).map((r) => `${r.a.key} (${r.total})`)
w('## Größte Lücken (Kurzliste)')
w()
w('Aus den Zahlen abgeleitet; Reihenfolge nach Gewicht für den Weg zum ersten echten Einsatz.')
w()
const areaRowOf = (prefix) => areaRows.find((r) => r.a.key.startsWith(prefix))
const testedOf = (prefix) => { const r = areaRowOf(prefix); return r ? `${r.tested} von ${r.impl}` : '–' }
const gaps = [
  `Nur die im Kurzfazit genannten Pfade sind auf dem echten Host gelaufen. Im Incus-Backend sind ${nexusdRows.filter((r) => r.incus === 'umgesetzt').length} nexusd-Operationen umgesetzt, ${nexusdRows.filter((r) => r.incus === 'Stub' || r.incus === 'nicht umgesetzt').length} Stub und ${nexusdRows.filter((r) => !r.inCode).length} nur im Vertrag; der Rest ist nur gegen Fake oder Incus-Mock getestet.`,
  `${planned.length} von ${total} API-Operationen (${pct(planned.length, total)} %) antworten noch 501 (Selbstregistrierung, Beta, Backlog B1).`,
  `Bereiche ohne eine einzige umgesetzte Operation: ${gapAreas.join('; ') || 'keine'}.`,
  'OS-Image (Debian 13, mkosi, A/B-Updates) ist im Repo, aber auf dem Host nicht als Update- und Rollback-Lauf dokumentiert; dm-verity ist nicht umgesetzt (Stufe 0 der Roadmap).',
  `Mail (Stufe 3): Postfächer, Queue und Spam sind nur im Vertrag bzw. gegen Fake getestet (${testedOf('Mail (Server')} umgesetzte Operationen getestet). DNS (${testedOf('DNS (Zonen')}) und Zertifikate sind umgesetzt, auf dem Host nicht verifiziert.`,
  `Sicherheitsstack: Einbruchsabwehr ${testedOf('Sicherheitsstack: Einbruchsabwehr')} Operationen getestet, WordPress ${testedOf('WordPress-Toolkit')}. Auf dem Host nur das Signatur-Update in p-scan geprüft.`,
  `KI (${testedOf('KI & Assistent')} getestet) und Automatisierungen (${testedOf('Automatisierungen')} getestet) sind umgesetzt; auf dem Host nicht geprüft.`,
  'Dateimanager, Web-Terminal und SSH sind umgesetzt und gegen Fake oder Incus-Mock getestet; Laufzeiten (`runtime.install`) und Paketverwaltung (`package.*`) nur im Vertrag.',
  'MCP-Server, Terraform-Provider und `nexus.yaml` fehlen (die CLI selbst passt zum aktuellen Vertrag).',
  `Plesk-Importer, Fachsystem-Connectoren, VMs/GPU, Multi-Node-Failover, KI Ebene C: nur Roadmap; ${openDecisions.filter((d) => !d.done).length} offene Grundsatzentscheidungen (z. B. Rechtsform, Name, Budget).`,
]
gaps.forEach((g, i) => w(`${i + 1}. ${g}`))
w()

w('## Geplant / nicht begonnen (aus Roadmap, ADRs, Vision)')
w()
w('### Roadmap-Stufen (`docs/roadmap/stages.md`)')
w()
w('| Stufe | Inhalt | Fertig, wenn … |')
w('|---|---|---|')
for (const r of stagesRows) w(`| ${esc(r[0])} | ${esc(r[1])} | ${esc(r[2])} |`)
w()
w('### Konzept-Punkte ohne (oder mit Teil-)Code, geprüft am Code')
w()
w('| Punkt | Stufe | Befund im Code | Quelle |')
w('|---|---|---|---|')
for (const [n, s, f, q] of CONCEPT) w(`| ${esc(n)} | ${s} | ${esc(f())} | ${q} |`)
w()
w('### Backlog')
w()
w('| # | Thema | Status |')
w('|---|---|---|')
for (const b of backlog) w(`| ${b[0]} | ${esc(b[1])} | ${esc(b[2])} |`)
w()
w('### Offene Entscheidungen (`docs/decisions/open-decisions.md`)')
w()
w('| # | Frage | Stand |')
w('|---|---|---|')
for (const d of openDecisions) w(`| ${d.n} | ${esc(d.q)} | ${d.done ? 'entschieden' : 'offen'} |`)
w()
w('### ADRs')
w()
w('| ADR | Titel | Status |')
w('|---|---|---|')
for (const a of adrReadme) w(`| ${a.id} | ${esc(a.title)} | ${esc(a.status)} |`)
w()
w('Alle ADRs sind Entscheidungen, keine Umsetzungsnachweise. Welche Teile umgesetzt sind, zeigt die Bereichstabelle.')
w()

// Anhang A
w('## Anhang A: Alle API-Operationen')
w()
w('Spalten: **Impl.** ✓ = umgesetzt (nicht 501), 501 = Platzhalter, ? = nicht geroutet; **Test** ✓ = PHPUnit fragt den Pfad an; **Echt** ✓ = in `RealNexusdTest`; **UI** ✓ = eine UI-Seite ruft sie auf; **CLI** ✓ = ein CLI-Befehl ruft sie auf.')
w()
if (noRoute.length) w(`Achtung: ${noRoute.length} Operationen sind nicht geroutet (${noRoute.map((o) => o.id).join(', ')}).\n`)
if (unassigned.length) w(`Achtung: ${unassigned.length} Operationen sind keinem Bereich zugeordnet (${unassigned.map((o) => o.id).join(', ')}).\n`)
const areaOrder = [...AREAS.map((a) => a.key), '(nicht zugeordnet)']
for (const key of areaOrder) {
  const list = ops.filter((o) => o.area === key)
  if (!list.length) continue
  w(`### ${key}`)
  w()
  w('| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |')
  w('|---|---|---|---|---|---|---|---|---|')
  for (const o of list) w(`| \`${o.id}\` | ${o.method} \`${o.prefix}${o.path}\` | ${esc(o.cap)} | ${o.implemented ? '✓' : o.placeholder ? '501' : '?'} | ${mark(o.tested)} | ${mark(o.real)} | ${mark(o.ui)} | ${mark(o.cli)} | ${esc(o.summary)} |`)
  w()
}

// Anhang B
w('## Anhang B: nexusd-Operationen je Backend')
w()
w(`Quelle: Operationstabellen in \`contracts/nexusd-ops.md\` gegen die Läufer in \`components/nexusd/internal/api/api.go\` und die Backends in \`internal/backend/{fake,incus}\`. **Hinweis:** „Incus umgesetzt“ heißt: Code vorhanden und in Tests gegen den nachgebauten Incus-REST-Mock geprüft. Welche Pfade auf dem echten Host gelaufen sind, steht im Kurzfazit.`)
w()
w(`Im Vertrag: ${contractNexusd.size} Operationen; im Code mit Läufer und Schema: ${nexusdImplemented}; Fake-Backend umgesetzt: ${nexusdRows.filter((r) => r.fake === 'umgesetzt').length}; Incus umgesetzt: ${nexusdRows.filter((r) => r.incus === 'umgesetzt').length}; Handler (backend-unabhängig): ${nexusdRows.filter((r) => r.fake === 'Handler').length}.`)
w()
w('Fake: „nicht unterstützt“ = Operation antwortet `backend.error` (eingebettetes `backend.Unsupported`). Incus: „Stub“ = Methode antwortet „not implemented“; „nicht umgesetzt“ = nicht überschrieben, also ebenfalls `backend.error`.')
w()
w('| Operation | Abschnitt im Vertrag | Im Code | Fake | Incus | Tests |')
w('|---|---|---|---|---|---|')
for (const r of nexusdRows) w(`| \`${r.op}\` | ${esc(r.section)} | ${r.inCode ? '✓' : 'nur Vertrag'} | ${r.fake} | ${r.incus} | ${r.tests.join(', ') || (r.inCode ? 'ohne direkten Test' : '–')} |`)
w()
const codeNotContract = [...codeOps.keys()].filter((o) => !contractNexusd.has(o))
if (codeNotContract.length) { w(`Im Code, aber nicht in der Operationstabelle des Vertrags: ${codeNotContract.map((o) => `\`${o}\``).join(', ')}.`); w() }

// Anhang C
w('## Anhang C: UI-Seiten')
w()
w('„Status“ vergleicht die API-Aufrufe der Seite (samt eingebundener Teilkomponenten) mit den Routen der Control Plane: *echte Daten*, *teils echt*, *nur Platzhalter (501)* oder *ohne API-Aufruf*. Aufrufe mit dynamisch gebautem Pfad werden nicht erkannt.')
w()
w('| Route | Titel (i18n) | Fähigkeiten | API-Aufrufe | Status |')
w('|---|---|---|---|---|')
for (const r of uiRoutes) w(`| \`${r.path || '/'}\` | ${esc(r.title)} | ${esc(r.caps || '–')} | ${r.calls?.length ?? 0} | ${r.status} |`)
w()
w('Seiten, die nur 501-Operationen aufrufen, zeigen „Bald verfügbar“ bzw. Demodaten.')
w()
w('### Navigation (`components/ui/src/nav.ts`)')
w()
w('| Eintrag | Ziel | Gruppe | Sichtbar mit Fähigkeit | Stufe |')
w('|---|---|---|---|---|')
for (const n of nav) w(`| ${n.id} | \`${n.to}\` | ${n.group} | ${esc(n.caps)} | ${n.tier} |`)
w()
const stubUi = ops.filter((o) => o.ui && !o.implemented)
w(`UI ruft ${allUiCalls.size} verschiedene Operationen auf, davon ${stubUi.length} noch 501${stubUi.length ? ': ' + stubUi.map((o) => `\`${o.id}\``).join(', ') : ''}.`)
w()

// Anhang D
w('## Anhang D: CLI `nexus`')
w()
w('Quelle: Befehlstabelle in `components/cli/README.md`. Die Spalte „im Vertrag“ zeigt, ob der aufgerufene Pfad im aktuellen `openapi.yaml` existiert.')
w()
w('| Befehl | Wirkung | API laut README | im aktuellen Vertrag | umgesetzt in Control Plane |')
w('|---|---|---|---|---|')
for (const c of cliCmds) {
  const inContract = c.known.length ? (c.known.every((k) => k.op) ? 'ja' : c.known.some((k) => k.op) ? 'teils' : 'nein (alte API)') : '–'
  const impl2 = c.known.length && c.known.every((k) => k.op) ? (c.known.every((k) => k.op.implemented) ? 'ja' : 'teils 501') : '–'
  w(`| \`${esc(c.cmd)}\` | ${esc(c.wirkung)} | ${esc(c.api)} | ${inContract} | ${impl2} |`)
}
w()
w('## So aktualisieren')
w()
w('`node scripts/feature-status.mjs` (benötigt `npm ci` in `components/ui`, dort liegt das Paket `yaml`). Testlauf-Ergebnisse oben im Skript (`TEST_RUNS`) nach den Läufen `bin/phpunit`, `npx vitest run`, `make test` nachtragen.')
w()

const out = md.join('\n')
if (process.argv.includes('--stdout')) process.stdout.write(out)
else {
  writeFileSync(P('docs/feature-status.md'), out)
  console.log(`docs/feature-status.md geschrieben: ${total} Operationen, ${impl.length} umgesetzt, ${tested.length} getestet, ${real.length} mit echter nexusd, ${planned.length} geplant.`)
}
