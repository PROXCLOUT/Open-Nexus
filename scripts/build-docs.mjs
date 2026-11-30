#!/usr/bin/env node
/**
 * Baut die Dokumentation für Menschen und KI.
 *
 * Quellen:  docs/handbuch/**, docs/decisions/*.md, contracts/*.md, contracts/openapi.yaml
 * Ergebnis: components/ui/public/docs/index.json        Seiten (HTML, Überschriften, Klartext)
 *           components/ui/public/docs/search.json       MiniSearch-Index (Abschnitte)
 *           components/ui/public/docs/llms.txt / llms-full.txt / md/**   KI-freundliche Fassungen
 *           components/ui/public/docs/opennexus-skill.zip                Claude-Skill "opennexus"
 *           docs/llms.txt, docs/llms-full.txt, docs/handbuch/index.md   (im Repository eingecheckt; nur mit --repo, z. B. `npm run docs:repo`)
 *
 * Abhängigkeiten (marked, minisearch, yaml) kommen aus components/ui/node_modules.
 * Aufruf: npm run docs (in components/ui) oder node scripts/build-docs.mjs
 */
import { readFileSync, writeFileSync, mkdirSync, readdirSync, statSync, rmSync, existsSync } from 'node:fs'
import { dirname, join, relative, resolve, posix } from 'node:path'
import { fileURLToPath } from 'node:url'
import { createRequire } from 'node:module'
import { deflateRawSync } from 'node:zlib'

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const UI = join(ROOT, 'components/ui')
const OUT = join(UI, 'public/docs')
const require = createRequire(join(UI, 'package.json'))
const { marked } = require('marked')
const MiniSearch = require('minisearch')
const YAML = require('yaml')

const rel = (p) => relative(ROOT, p).split('\\').join('/')
const walk = (d) => readdirSync(d).sort().flatMap((f) => (statSync(join(d, f)).isDirectory() ? walk(join(d, f)) : [join(d, f)]))
const read = (p) => readFileSync(p, 'utf8')

// ---------------------------------------------------------------- Quellen

const AUDIENCES = ['kunden', 'admin', 'entwickler', 'betrieb', 'referenz']
const SECTIONS = {
  start: 'Start',
  kunden: 'Kunden',
  admin: 'Betreiber (Admin)',
  entwickler: 'Entwickler',
  betrieb: 'Betrieb',
  referenz: 'Referenz',
  entscheidungen: 'Entscheidungen (ADR)',
  vertraege: 'Verträge',
}
/** Reihenfolge innerhalb einer Gruppe in llms-full.txt: Glossar, Konzepte, Anleitungen, Referenz. */
const KIND_ORDER = { glossary: 0, concept: 1, howto: 2, reference: 3 }
const REFERENCE_PAGES = new Set(['entwickler/api', 'entwickler/cli'])

/** @returns {Array<{id,path,section,audience,customer,kind,source}>} */
function collectSources() {
  const out = []
  const add = (abs, o) => out.push({ path: rel(abs), source: read(abs), ...o })
  const hb = join(ROOT, 'docs/handbuch')
  for (const abs of walk(hb).filter((f) => f.endsWith('.md'))) {
    const r = rel(abs).replace('docs/handbuch/', '').replace(/\.md$/, '')
    if (r === 'index') continue // wird von diesem Skript erzeugt
    const [dir] = r.split('/')
    if (AUDIENCES.includes(dir) && r.includes('/')) {
      const kind = dir === 'betrieb' ? 'concept' : REFERENCE_PAGES.has(r) ? 'reference' : 'howto'
      add(abs, { id: r, section: dir, audience: dir, customer: dir === 'kunden', kind })
    } else if (r === 'README') add(abs, { id: 'start', section: 'start', audience: 'referenz', customer: true, kind: 'concept' })
    else if (r === 'glossar') add(abs, { id: 'glossar', section: 'referenz', audience: 'referenz', customer: true, kind: 'glossary' })
    else if (r === 'faq') add(abs, { id: 'faq', section: 'referenz', audience: 'referenz', customer: true, kind: 'glossary' })
  }
  for (const abs of walk(join(ROOT, 'docs/decisions')).filter((f) => f.endsWith('.md'))) {
    const name = rel(abs).split('/').pop().replace(/\.md$/, '')
    add(abs, { id: `adr/${name}`, section: 'entscheidungen', audience: 'referenz', customer: false, kind: 'concept' })
  }
  for (const abs of walk(join(ROOT, 'contracts')).filter((f) => f.endsWith('.md'))) {
    const name = rel(abs).split('/').pop().replace(/\.md$/, '')
    add(abs, { id: `contracts/${name}`, section: 'vertraege', audience: 'referenz', customer: false, kind: 'reference' })
  }
  return out
}

// ---------------------------------------------------------------- Operationsindex aus openapi.yaml

function operationIndex() {
  const spec = YAML.parse(read(join(ROOT, 'contracts/openapi.yaml')))
  const tagDesc = Object.fromEntries((spec.tags ?? []).map((t) => [t.name, t.description ?? '']))
  const byTag = new Map()
  for (const [path, item] of Object.entries(spec.paths ?? {})) {
    for (const method of ['get', 'post', 'put', 'patch', 'delete']) {
      const op = item[method]
      if (!op) continue
      const tag = op.tags?.[0] ?? 'Sonstige'
      const flags = ['x-reauth', 'x-approval', 'x-content'].filter((f) => op[f]).map((f) => f.slice(2))
      if (!byTag.has(tag)) byTag.set(tag, [])
      byTag.get(tag).push({ operationId: op.operationId ?? '', method: method.toUpperCase(), path, summary: op.summary ?? '', capability: op['x-capability'] ?? '', flags })
    }
  }
  const md = [
    '# API-Operationen',
    '',
    'Alle Operationen der öffentlichen REST-API (`/api/v1`), nach Tag gruppiert. Generiert aus `contracts/openapi.yaml`; die Quelle ist maßgeblich.',
    '',
    '> Stand: generiert aus dem Vertrag. Ein Eintrag hier heißt nicht, dass die Funktion im Code schon vollständig umgesetzt ist (siehe Stand-Zeilen im Handbuch).',
    '',
    'Spalten: `x-capability` = nötige Fähigkeit; Schutz: `reauth` = erneute Bestätigung (Header `X-Nexus-Reauth`), `approval` = zweite Signatur, `content` = Kundeninhalt (Support-Freigabe nötig).',
    '',
  ]
  let count = 0
  for (const [tag, ops] of [...byTag.entries()].sort((a, b) => a[0].localeCompare(b[0]))) {
    md.push(`## ${tag}`, '')
    if (tagDesc[tag]) md.push(tagDesc[tag], '')
    md.push('| operationId | Methode | Pfad | Zusammenfassung | x-capability | Schutz |', '|---|---|---|---|---|---|')
    for (const o of ops) {
      md.push(`| \`${o.operationId}\` | ${o.method} | \`${o.path}\` | ${o.summary.replace(/\|/g, '/')} | \`${o.capability}\` | ${o.flags.join(', ')} |`)
      count++
    }
    md.push('')
  }
  return { markdown: md.join('\n'), count, tags: byTag.size }
}

// ---------------------------------------------------------------- Markdown -> HTML

const slugify = (s) => s.toLowerCase().replace(/<[^>]+>/g, '').replace(/[^\p{L}\p{N}\s-]/gu, '').trim().replace(/\s+/g, '-')
const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
const decode = (s) => s.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&')
const htmlToText = (h) => decode(h.replace(/<(script|style)[\s\S]*?<\/\1>/g, ' ').replace(/<\/(p|li|h\d|tr|pre|blockquote|table|ul|ol)>/g, '\n').replace(/<[^>]+>/g, ' ')).replace(/[ \t]+/g, ' ').replace(/ ?\n ?/g, '\n').replace(/\n{2,}/g, '\n').trim()

const statusOf = (stand) => {
  const s = stand.toLowerCase()
  if (s.startsWith('verfügbar') || s.startsWith('verfuegbar')) return 'available'
  if (s.startsWith('in umsetzung')) return 'wip'
  if (s.startsWith('geplant')) return 'planned'
  return 'info'
}

function renderPage(src, pathToId) {
  const used = new Map()
  const headings = []
  const renderer = new marked.Renderer()
  renderer.html = ({ text }) => esc(text) // rohes HTML aus Markdown wird nie ausgeliefert
  renderer.heading = function ({ tokens, depth }) {
    const inner = this.parser.parseInline(tokens)
    const text = htmlToText(inner)
    let slug = slugify(text) || 'abschnitt'
    const n = used.get(slug) ?? 0
    used.set(slug, n + 1)
    if (n) slug = `${slug}-${n}`
    headings.push({ level: depth, slug, text })
    return `<h${depth} id="${slug}">${inner}</h${depth}>\n`
  }
  renderer.link = function ({ href, title, tokens }) {
    const inner = this.parser.parseInline(tokens)
    const t = title ? ` title="${esc(title)}"` : ''
    if (/^https?:\/\//.test(href)) return `<a href="${esc(href)}"${t} rel="noopener noreferrer" target="_blank">${inner}</a>`
    if (href.startsWith('#')) return `<a href="${esc(href)}"${t}>${inner}</a>`
    const [file, anchor] = href.split('#')
    if (file.endsWith('.md')) {
      const target = pathToId(posix.normalize(posix.join(posix.dirname(src.path), file)))
      if (target) return `<a href="/docs/${target}${anchor ? `#${anchor}` : ''}"${t} data-doc="${target}">${inner}</a>`
    }
    // Ziel liegt außerhalb der Dokumentation im Panel (Repository-Datei): nur Text, kein toter Link.
    return `<span class="doc-ref" title="${esc(posix.normalize(posix.join(posix.dirname(src.path), file)))}">${inner}</span>`
  }
  renderer.code = ({ text, lang }) => `<pre class="doc-code"${lang ? ` data-lang="${esc(lang)}"` : ''}><code>${esc(text)}</code></pre>\n`
  renderer.table = function (token) {
    const head = token.header.map((c) => `<th${c.align ? ` style="text-align:${c.align}"` : ''}>${this.parser.parseInline(c.tokens)}</th>`).join('')
    const rows = token.rows.map((r) => `<tr>${r.map((c) => `<td>${this.parser.parseInline(c.tokens)}</td>`).join('')}</tr>`).join('')
    return `<div class="doc-table"><table><thead><tr>${head}</tr></thead><tbody>${rows}</tbody></table></div>\n`
  }

  const tokens = marked.lexer(src.source)
  // Titel, Zusammenfassung, Stand
  let title = src.path
  let summary = ''
  let stand = ''
  let sawTitle = false
  for (const t of tokens) {
    if (!sawTitle && t.type === 'heading' && t.depth === 1) { title = t.text; sawTitle = true; continue }
    if (!sawTitle) continue
    if (t.type === 'space') continue
    if (!summary && t.type === 'paragraph') { summary = htmlToText(marked.parseInline(t.text)); continue }
    if (!stand && t.type === 'blockquote') {
      const m = t.text.replace(/\*\*/g, '').match(/^\s*Stand:\s*([\s\S]+)/)
      if (m) { stand = m[1].replace(/\s+/g, ' ').trim(); break }
    }
    if (t.type === 'heading') break
  }

  // Abschnitte: Klartext je Überschrift, Offsets in den Gesamttext
  let html = ''
  let text = ''
  const sections = []
  let current = { slug: '', heading: title, level: 1, start: 0 }
  const closeSection = () => { current.end = text.length; if (current.end > current.start) sections.push(current) }
  const parserOpts = { renderer, gfm: true }
  for (const tok of tokens) {
    const h = marked.parser([tok], parserOpts)
    html += h
    if (tok.type === 'heading' && tok.depth > 1) {
      closeSection()
      const hd = headings[headings.length - 1]
      current = { slug: hd.slug, heading: hd.text, level: tok.depth, start: text.length }
    }
    const t = htmlToText(h)
    if (t) text += (text ? '\n' : '') + t
    if (tok.type === 'heading' && tok.depth > 1) current.start = text.length - htmlToText(h).length
  }
  closeSection()
  // Titel-Überschrift: erste Sektion zeigt auf den Seitenanfang
  const toc = headings.filter((h) => h.level >= 2 && h.level <= 3)
  return { title, summary, stand, status: stand ? statusOf(stand) : null, headings: toc, html, text, sections }
}

// ---------------------------------------------------------------- Seiten bauen

function buildPages() {
  const sources = collectSources()
  const op = operationIndex()
  sources.push({ id: 'contracts/api-operations', path: 'contracts/openapi.yaml', source: op.markdown, section: 'vertraege', audience: 'referenz', customer: false, kind: 'reference', generated: true })
  const pathToId = (p) => sources.find((s) => s.path === p)?.id
  const pages = sources.map((src) => ({ id: src.id, path: src.path, section: src.section, audience: src.audience, customer: src.customer, kind: src.kind, source: src.source, ...renderPage(src, pathToId) }))
  // Übersichtsseite (generiert): alle Seiten nach Zielgruppe mit Einzeiler
  const map = ['# Handbuch: Seitenübersicht', '', 'Alle Seiten des Handbuchs nach Zielgruppe, jeweils mit einer Zeile Zusammenfassung und Stand. Diese Seite wird von `scripts/build-docs.mjs` erzeugt.', '', '> Stand: generiert aus den Handbuchseiten.', '']
  const groups = [['kunden', 'Kunden'], ['admin', 'Betreiber (Admin)'], ['entwickler', 'Entwickler'], ['betrieb', 'Betrieb']]
  for (const [a, label] of groups) {
    map.push(`## ${label}`, '')
    for (const p of pages.filter((x) => x.section === a)) {
      const file = p.path.replace('docs/handbuch/', '')
      map.push(`- [${p.title}](${file})${p.stand ? ` [Stand: ${p.stand.split('.')[0]}]` : ''}: ${p.summary}`)
    }
    map.push('')
  }
  map.push('## Nachschlagen', '')
  for (const id of ['glossar', 'faq']) { const p = pages.find((x) => x.id === id); map.push(`- [${p.title}](${p.path.replace('docs/handbuch/', '')}): ${p.summary}`) }
  map.push('')
  const mapSrc = { id: 'index', path: 'docs/handbuch/index.md', source: map.join('\n'), section: 'start', audience: 'referenz', customer: true, kind: 'concept', generated: true }
  sources.push(mapSrc)
  pages.splice(1, 0, { id: mapSrc.id, path: mapSrc.path, section: mapSrc.section, audience: mapSrc.audience, customer: true, kind: mapSrc.kind, source: mapSrc.source, ...renderPage(mapSrc, (p) => (p === 'docs/handbuch/index.md' ? 'index' : pathToId(p))) })
  return { pages, mapMarkdown: mapSrc.source, opCount: op.count, opTags: op.tags, opMarkdown: op.markdown }
}

// ---------------------------------------------------------------- Suchindex

function buildSearch(pages) {
  const ms = new MiniSearch({ fields: ['title', 'heading', 'body'], storeFields: ['page', 'slug'], idField: 'key', searchOptions: { boost: { title: 3, heading: 2 }, prefix: true, fuzzy: 0.15, combineWith: 'AND' }, extractField: (d, f) => d[f] })
  const docs = []
  for (const p of pages) {
    const intro = { key: `${p.id}#`, page: p.id, slug: '', title: p.title, heading: '', body: `${p.summary}\n${p.sections.find((s) => !s.slug)?.text ?? ''}` }
    docs.push(intro)
    for (const s of p.sections.filter((x) => x.slug)) docs.push({ key: `${p.id}#${s.slug}`, page: p.id, slug: s.slug, title: p.title, heading: s.heading, body: p.text.slice(s.start, s.end) })
  }
  ms.addAll(docs)
  return ms
}

// ---------------------------------------------------------------- llms.txt / llms-full.txt

const stripDecor = (md, pathToId, filePath) => md
  .replace(/<!--[\s\S]*?-->/g, '')
  .replace(/^\s*([-*_])\1{2,}\s*$/gm, '')
  .replace(/^> \*{0,2}Stand:\*{0,2}\s*(.+)$/gm, (_, s) => `[Stand: ${s.replace(/\*\*/g, '').trim()}]`)
  .replace(/\[([^\]]+)\]\(([^)#\s]+\.md)(#[^)]*)?\)/g, (m, text, href) => {
    const id = pathToId(posix.normalize(posix.join(posix.dirname(filePath), href)))
    return id ? `${text} (siehe ${id})` : text
  })
  .replace(/\n{3,}/g, '\n\n')
  .trim()

const SUMMARY = 'OpenNexus OS ist eine Hosting-Distribution mit Control Plane (PHP), Host-Agent nexusd (Go), Vue-Panel und öffentlicher REST-API. Das Modell lautet Kunde → Abonnement → Projekt → Umgebung → Services, Domains, Sicherungen; jedes Projekt läuft isoliert in einer eigenen Zelle. Gefährliche Aktionen folgen „Planen, dann bestätigen“, Geheimnisse werden nur einmal angezeigt. Das Handbuch ist deutsch; jede Seite beginnt mit einer Zusammenfassung und einer Stand-Zeile (verfügbar, in Umsetzung, geplant).'

/** Zielgruppe einer Seite für llms.txt: kunden | admin | betrieb | entwickler; Start, Glossar und FAQ gelten für alle, Verträge und Entscheidungen sind Referenz. */
const audienceTag = (p) => (['kunden', 'admin', 'betrieb', 'entwickler'].includes(p.section) ? p.section : ['start', 'index', 'glossar', 'faq'].includes(p.id) ? 'alle' : 'referenz')

function buildLlms(pages, { mapBase }) {
  const L = ['# OpenNexus OS', '', `> ${SUMMARY}`, '', 'Für Agenten: Zuerst das Glossar und die Konzepte lesen, dann die Anleitungen zur Zielgruppe. Den Stand einer Funktion immer der Stand-Zeile der Seite entnehmen. Jede Zeile nennt die Zielgruppe (kunden, admin, betrieb, entwickler; alle = Start, Glossar und FAQ; referenz = Verträge und Entscheidungen): Kunden dürfen nur kunden-Seiten bekommen. Der gesamte Inhalt in einer Datei: llms-full.txt. Als Claude-Skill: opennexus-skill.zip. Der KI-Assistent im Panel nutzt dieselben Handbuchseiten (Abschnitte, nach Zielgruppe gefiltert; `bin/console nexus:ai:docs-index`).', '']
  const group = (title, filter) => {
    const list = pages.filter(filter)
    if (!list.length) return
    L.push(`## ${title}`, '')
    for (const p of list) L.push(`- [${p.title}](${mapBase(p)}): ${p.summary || p.title} [Zielgruppe: ${audienceTag(p)}]${p.stand ? ` [Stand: ${p.stand.split('.')[0]}]` : ''}`)
    L.push('')
  }
  group('Start und Nachschlagen', (p) => ['start', 'index', 'glossar', 'faq'].includes(p.id))
  group('Kunden', (p) => p.section === 'kunden')
  group('Betreiber (Admin)', (p) => p.section === 'admin')
  group('Entwickler', (p) => p.section === 'entwickler')
  group('Betrieb und Architektur', (p) => p.section === 'betrieb')
  group('Verträge (Schnittstellen)', (p) => p.section === 'vertraege')
  L.push('## Optional', '')
  for (const p of pages.filter((x) => x.section === 'entscheidungen')) L.push(`- [${p.title}](${mapBase(p)}): ${p.summary || p.title}`)
  L.push('')
  return L.join('\n')
}

function buildFull(pages) {
  const pathToId = (p) => pages.find((x) => x.path === p)?.id
  const rank = (p) => (p.id === 'glossar' ? 0 : p.id === 'faq' ? 1 : p.id === 'start' || p.id === 'index' ? 2 : 10 + KIND_ORDER[p.kind] * 10)
  const order = [...pages].sort((a, b) => rank(a) - rank(b) || pages.indexOf(a) - pages.indexOf(b))
  const parts = ['# OpenNexus OS: Gesamte Dokumentation', '', `> ${SUMMARY}`, '', 'Reihenfolge: Glossar, Konzepte, Anleitungen, Referenz. Jede Seite beginnt mit `# Seite: id (Quelle, Zielgruppe)`, danach folgt der Titel und `[Stand: …]`. Querverweise stehen als „(siehe id)“.', '']
  for (const p of order) parts.push(`<!-- ${p.id} -->`.replace(/<!--|-->/g, '').trim() && `\n\n# Seite: ${p.id} (Quelle: ${p.path}; Zielgruppe: ${audienceTag(p)})\n\n${stripDecor(p.source, pathToId, p.path).replace(/^# .+$/m, `## ${p.title}`)}`)
  return parts.join('\n').replace(/\n{3,}/g, '\n\n').trim() + '\n'
}

// ---------------------------------------------------------------- Skill

const SKILL_MD = `---
name: opennexus
description: Use when operating, developing for, or answering questions about an OpenNexus OS installation (hosting control plane with projects, environments, services, domains, backups, security center). Covers the resource model, the plan-then-confirm safety rules and where to find API operations, events, error states and handbook pages.
---

# OpenNexus OS

OpenNexus OS is a hosting distribution: a control plane (PHP), a host agent (nexusd, Go), a Vue panel and one public REST API (\`/api/v1\`, bearer token). Panel, CLI and agents use only that API. The documentation is German; answer in the language of the user.

## Resource model

Customer (Kunde) -> Subscription (Abonnement = quota, permission and billing ceiling) -> Project (hard isolation boundary, one cell per environment, placed on a node) -> Environment (production, staging, preview) -> Services (website, app from Git or image, database, catalog service), Domains, Backups. Other areas: Security center (findings, quarantine, rules), Audit (tamper-evident), Automations (+ approvals), AI (providers, models, gateway at \`/ai/v1\`), Store (signed catalog), Servers (nodes, cells), Software updates, Billing (Stripe connector).

Visibility follows capabilities (\`x-capability\` per operation, \`permissions\` per resource), never role names. Resources you may not see return 404; visible but forbidden actions return \`403 auth.forbidden\`.

## Safety rules (always follow)

1. **Plan, then confirm.** Destructive or far-reaching actions take \`{confirm: boolean}\`. Without \`confirm: true\` the server returns a plan (nothing happens). Show the plan to the human, get an explicit yes, only then repeat with \`confirm: true\`. Updates also need the planned \`version\`; bulk actions are bound by \`planHash\` (max 200 items).
2. **Never expose secrets.** Passwords, API keys, tokens and webhook secrets appear once at creation (or in a job result on first read). Do not log, echo, commit or paste them; reading shows only \`...Set: true\` or a prefix.
3. **Reauth and approval.** Operations marked \`x-reauth\` need the header \`X-Nexus-Reauth\` from \`POST /auth/reauth\` (a human re-confirms; 403 \`auth.reauth_required\`). \`x-approval\` actions need a second signature from a human (403 \`approval.required\`). Service-account tokens (\`nxsa_...\`) never get to skip human approval for destructive actions. \`x-content\` = customer content; operators need an active support grant (\`support.access_required\`).
4. **Rules are enforced, not negotiable.** \`422 policy.violation\` lists the violated rule ids; do not try to work around them. Loosening needs a time-limited exception made by an operator.
5. **Check the status line.** Every handbook page has \`[Stand: ...]\`: available (dev state), in progress, or planned. Never present planned features as working. Only a restore-tested backup counts as a backup.
6. **Addressing.** Use ULIDs (26 chars) for ids; names and slugs are display only. Async work returns 202 + a job; poll \`/jobs/{id}\`.

## How to find things (progressive disclosure)

Read only what you need from \`references/\`:

| Need | File |
|---|---|
| Unknown term | \`references/glossary.md\` (and \`references/faq.md\`) |
| Which endpoint, which capability | \`references/api-operations.md\` (grep for operationId, path or tag) |
| Events, webhook payloads | \`references/events.md\` |
| Error codes, meaning, what to tell the user | \`references/error-states.md\` |
| Security rules, modes, exceptions | \`references/security-rules.md\` |
| Customer how-tos (domain, website, backups, team, billing) | \`references/kunden/*.md\` |
| Operator tasks (install, servers, plans, security, Stripe, updates, troubleshooting) | \`references/admin/*.md\` |
| Developer tasks (API, CLI, deploy, env vars, databases, logs) | \`references/entwickler/*.md\` |
| Architecture and operation | \`references/betrieb/*.md\` |
| Other contracts (billing, integrations, webhooks, ...) | \`references/contracts/*.md\` |

Start with \`references/index.md\` for a one-line summary of every page. Each page belongs to an audience (\`kunden\`, \`admin\`, \`betrieb\`, \`entwickler\`); never show \`admin\`, \`betrieb\` or \`entwickler\` content to a customer. The panel's own AI assistant draws on exactly these pages (chunked by heading, filtered by audience, cited as \`/docs/<page>#<anchor>\`). For the full OpenAPI contract use the repository file \`contracts/openapi.yaml\` or \`GET /api/v1/openapi.json\` when available.

## Working method

1. Identify the audience (customer, operator, developer) and use that section's pages.
2. Look up the operation and its capability before calling the API; use list filters (\`page\`, \`perPage\`, \`q\`, \`sort\`).
3. Plan first, show the plan, wait for confirmation, then execute and follow the job to the end.
4. On errors, look up the code in \`references/error-states.md\` and explain it in plain language with the next step.
`

function skillFiles(pages, opMarkdown, mapMarkdown) {
  const files = new Map()
  const pathToId = (p) => pages.find((x) => x.path === p)?.id
  const refPath = (p) => {
    if (p.id === 'glossar') return 'glossary.md'
    if (p.id === 'faq') return 'faq.md'
    if (p.id === 'start') return 'handbook-start.md'
    if (p.id === 'index') return 'index.md'
    if (p.id === 'contracts/api-operations') return 'api-operations.md'
    if (['contracts/events', 'contracts/error-states', 'contracts/security-rules'].includes(p.id)) return p.id.replace('contracts/', '') + '.md'
    if (p.id.startsWith('contracts/')) return `${p.id}.md`
    if (p.id.startsWith('adr/')) return null // Entscheidungen gehören nicht ins Skill (lang, nur für Mitwirkende)
    return `${p.id}.md`
  }
  const idToRef = new Map(pages.map((p) => [p.id, refPath(p)]))
  for (const p of pages) {
    const f = refPath(p)
    if (!f) continue
    const md = p.generated && p.id === 'contracts/api-operations' ? opMarkdown : p.source
    // Verweise auf andere Seiten: Dateiname im Skill, sonst nur Text
    const fixed = stripDecor(md, pathToId, p.path).replace(/\(siehe ([^)]+)\)/g, (m, id) => (idToRef.get(id) ? `(siehe references/${idToRef.get(id)})` : ''))
    files.set(`opennexus/references/${f}`, fixed + '\n')
  }
  files.set('opennexus/SKILL.md', SKILL_MD)
  return files
}

// ---------------------------------------------------------------- ZIP (Stdlib)

const CRC = (() => { const t = new Uint32Array(256); for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0 } return t })()
const crc32 = (buf) => { let c = 0xffffffff; for (const b of buf) c = CRC[(c ^ b) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0 }

/** Minimaler ZIP-Schreiber (deflate, feste Zeitstempel: reproduzierbar). */
function zip(entries) {
  const chunks = []
  const central = []
  let offset = 0
  const DOS_TIME = 0, DOS_DATE = (2026 - 1980) << 9 | 1 << 5 | 1
  for (const [name, data] of entries) {
    const nameBuf = Buffer.from(name, 'utf8')
    const raw = Buffer.from(data)
    const comp = deflateRawSync(raw, { level: 9 })
    const crc = crc32(raw)
    const local = Buffer.alloc(30)
    local.writeUInt32LE(0x04034b50, 0); local.writeUInt16LE(20, 4); local.writeUInt16LE(0x0800, 6); local.writeUInt16LE(8, 8)
    local.writeUInt16LE(DOS_TIME, 10); local.writeUInt16LE(DOS_DATE, 12); local.writeUInt32LE(crc, 14)
    local.writeUInt32LE(comp.length, 18); local.writeUInt32LE(raw.length, 22); local.writeUInt16LE(nameBuf.length, 26)
    chunks.push(local, nameBuf, comp)
    const c = Buffer.alloc(46)
    c.writeUInt32LE(0x02014b50, 0); c.writeUInt16LE(0x031e, 4); c.writeUInt16LE(20, 6); c.writeUInt16LE(0x0800, 8); c.writeUInt16LE(8, 10)
    c.writeUInt16LE(DOS_TIME, 12); c.writeUInt16LE(DOS_DATE, 14); c.writeUInt32LE(crc, 16)
    c.writeUInt32LE(comp.length, 20); c.writeUInt32LE(raw.length, 24); c.writeUInt16LE(nameBuf.length, 28)
    c.writeUInt32LE(0o100644 << 16 >>> 0, 38); c.writeUInt32LE(offset, 42)
    central.push(c, nameBuf)
    offset += local.length + nameBuf.length + comp.length
  }
  const cdSize = central.reduce((n, b) => n + b.length, 0)
  const end = Buffer.alloc(22)
  end.writeUInt32LE(0x06054b50, 0); end.writeUInt16LE(entries.length, 8); end.writeUInt16LE(entries.length, 10)
  end.writeUInt32LE(cdSize, 12); end.writeUInt32LE(offset, 16)
  return Buffer.concat([...chunks, ...central, end])
}

// ---------------------------------------------------------------- Hauptprogramm

function main() {
  const { pages, mapMarkdown, opCount, opTags, opMarkdown } = buildPages()
  rmSync(OUT, { recursive: true, force: true })
  mkdirSync(join(OUT, 'md'), { recursive: true })

  const index = {
    generated: 'build',
    sections: Object.entries(SECTIONS).map(([id, title]) => ({ id, title })),
    pages: pages.map((p) => ({ id: p.id, title: p.title, summary: p.summary, section: p.section, audience: p.audience, customer: p.customer, kind: p.kind, status: p.status, stand: p.stand, path: p.path, headings: p.headings, text: p.text, sections: p.sections.map(({ slug, heading, level, start, end }) => ({ slug, heading, level, start, end })), html: p.html })),
  }
  writeFileSync(join(OUT, 'index.json'), JSON.stringify(index))
  writeFileSync(join(OUT, 'search.json'), JSON.stringify(buildSearch(pages)))

  // Markdown-Spiegel für llms.txt-Links im Panel
  for (const p of pages) {
    const f = join(OUT, 'md', `${p.id}.md`)
    mkdirSync(dirname(f), { recursive: true })
    writeFileSync(f, p.id === 'contracts/api-operations' ? opMarkdown : p.source)
  }
  const full = buildFull(pages)
  const llmsRepo = buildLlms(pages, { mapBase: (p) => (p.id === 'contracts/api-operations' ? '../contracts/openapi.yaml' : p.path.startsWith('docs/handbuch/') ? `handbuch/${p.path.slice('docs/handbuch/'.length)}` : p.path.startsWith('docs/') ? p.path.slice('docs/'.length) : `../${p.path}`) })
  const llmsPanel = buildLlms(pages, { mapBase: (p) => `md/${p.id}.md` })
  // The checked-in copies are only rewritten on request (`--repo`), so tests and builds never dirty the working tree.
  if (process.argv.includes('--repo')) {
    writeFileSync(join(ROOT, 'docs/llms.txt'), llmsRepo)
    writeFileSync(join(ROOT, 'docs/llms-full.txt'), full)
    writeFileSync(join(ROOT, 'docs/handbuch/index.md'), mapMarkdown + '\n')
  }
  writeFileSync(join(OUT, 'llms.txt'), llmsPanel)
  writeFileSync(join(OUT, 'llms-full.txt'), full)

  const files = skillFiles(pages, opMarkdown, mapMarkdown)
  const zipBuf = zip([...files.entries()].sort(([a], [b]) => a.localeCompare(b)))
  writeFileSync(join(OUT, 'opennexus-skill.zip'), zipBuf)

  const kb = (n) => `${(n / 1024).toFixed(0)} KB`
  const size = (f) => statSync(join(OUT, f)).size
  console.log(`docs: ${pages.length} Seiten, ${opCount} Operationen in ${opTags} Tags`)
  console.log(`  index.json ${kb(size('index.json'))}, search.json ${kb(size('search.json'))}, llms-full.txt ${kb(size('llms-full.txt'))}, skill.zip ${kb(zipBuf.length)} (${files.size} Dateien)`)
}

main()
