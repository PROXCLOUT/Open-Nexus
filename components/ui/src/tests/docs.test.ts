import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { createSSRApp, defineComponent, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import DocsNav from '../components/docs/DocsNav.vue'
import DocsSearch from '../components/docs/DocsSearch.vue'
import { groupPages, loadDocs, searchDocs, snippet, visiblePages, docsUrl, type DocsIndex } from '../components/docs/docsData'

const UI = join(__dirname, '..', '..')
const ROOT = join(UI, '..', '..')
const OUT = join(UI, 'public', 'docs')

let index: DocsIndex
let search: Awaited<ReturnType<typeof loadDocs>>['search']

beforeAll(async () => {
  // Always test the current docs, independent of `npm run docs` having run before.
  execFileSync('node', [join(ROOT, 'scripts', 'build-docs.mjs')], { stdio: 'pipe' })
  const files = new Map<string, string>(['index.json', 'search.json'].map((f) => [f, readFileSync(join(OUT, f), 'utf8')]))
  const loaded = await loadDocs(async (url) => ({ ok: true, text: async () => files.get(url.split('/').pop()!)! }))
  index = loaded.index
  search = loaded.search
}, 60_000)

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap((f) => (statSync(join(dir, f)).isDirectory() ? walk(join(dir, f)) : [join(dir, f)]))
}

describe('docs build', () => {
  it('indexes every handbook page', () => {
    const ids = new Set(index.pages.map((p) => p.id))
    const handbook = walk(join(ROOT, 'docs', 'handbuch')).filter((f) => f.endsWith('.md')).map((f) => f.slice(join(ROOT, 'docs', 'handbuch').length + 1))
    expect(handbook.length).toBeGreaterThanOrEqual(43)
    const missing = handbook.filter((f) => {
      const id = f === 'README.md' ? 'start' : f.replace(/\.md$/, '')
      return !ids.has(id)
    })
    expect(missing).toEqual([])
  })

  it('every handbook page has a summary, a Stand line and no skipped heading levels', () => {
    const bad: string[] = []
    for (const p of index.pages.filter((x) => !['vertraege', 'entscheidungen'].includes(x.section))) {
      if (!p.summary) bad.push(`${p.id}: summary`)
      if (!p.stand) bad.push(`${p.id}: stand`)
      let level = 1
      for (const hd of p.headings) {
        if (hd.level - level > 1) bad.push(`${p.id}: heading jump at ${hd.text}`)
        level = hd.level
      }
    }
    expect(bad).toEqual([])
  })

  it('produces a skill zip with a valid SKILL.md', () => {
    const zip = join(OUT, 'opennexus-skill.zip')
    expect(existsSync(zip)).toBe(true)
    const names = execFileSync('unzip', ['-Z1', zip], { encoding: 'utf8' }).split('\n').filter(Boolean)
    for (const n of ['opennexus/SKILL.md', 'opennexus/references/glossary.md', 'opennexus/references/api-operations.md', 'opennexus/references/events.md', 'opennexus/references/error-states.md', 'opennexus/references/security-rules.md', 'opennexus/references/kunden/domain-verbinden.md', 'opennexus/references/admin/sicherheit.md', 'opennexus/references/entwickler/api.md']) expect(names).toContain(n)
    expect(() => execFileSync('unzip', ['-tq', zip])).not.toThrow()
    const skill = execFileSync('unzip', ['-p', zip, 'opennexus/SKILL.md'], { encoding: 'utf8' })
    const fm = skill.match(/^---\nname: opennexus\ndescription: (.+)\n---\n/)
    expect(fm).not.toBeNull()
    expect(fm![1]).toMatch(/^Use when operating, developing for, or answering questions about an OpenNexus OS installation/)
    expect(skill.split('\n').length).toBeLessThan(80) // progressive disclosure: SKILL.md stays short
  })

  it('operation index covers every operationId of the contract', () => {
    const ops = readFileSync(join(OUT, 'md', 'contracts', 'api-operations.md'), 'utf8')
    const ids = [...readFileSync(join(ROOT, 'contracts', 'openapi.yaml'), 'utf8').matchAll(/^\s+operationId: (\w+)/gm)].map((m) => m[1])
    expect(ids.length).toBeGreaterThan(100)
    expect(ids.filter((id) => !ops.includes(`\`${id}\``))).toEqual([])
  })

  it('writes llms.txt and llms-full.txt in the llmstxt.org shape', () => {
    const llms = readFileSync(join(ROOT, 'docs', 'llms.txt'), 'utf8')
    expect(llms).toMatch(/^# OpenNexus OS\n\n> /)
    expect(llms).toMatch(/^## Kunden$/m)
    expect(llms).toMatch(/^- \[Domain verbinden\]\(handbuch\/kunden\/domain-verbinden\.md\): /m)
    const full = readFileSync(join(ROOT, 'docs', 'llms-full.txt'), 'utf8')
    expect(full).toContain('[Stand: verfügbar')
    expect(full.indexOf('# Seite: glossar')).toBeLessThan(full.indexOf('# Seite: kunden/domain-verbinden'))
    expect(full.indexOf('# Seite: kunden/domain-verbinden')).toBeLessThan(full.indexOf('# Seite: contracts/api-operations'))
  })
})

describe('docs search', () => {
  const pages = () => index.pages
  for (const [q, page] of [['Domain verbinden', 'kunden/domain-verbinden'], ['Quarantäne', 'admin/sicherheit'], ['Stripe', 'admin/abrechnung-stripe']] as const) {
    it(`finds "${q}"`, () => {
      const hits = searchDocs(search, pages(), q, 10)
      expect(hits.length).toBeGreaterThan(0)
      expect(hits.map((h) => h.pageId)).toContain(page)
    })
  }

  it('returns highlighted snippets as text parts', () => {
    const hit = searchDocs(search, pages(), 'Quarantäne')[0]
    expect(hit.parts.some((p) => p.hit && /quarantäne/i.test(p.text))).toBe(true)
  })

  it('snippet marks every query term', () => {
    const parts = snippet('Eine Domain ist die Adresse, unter der Besucher Sie finden.', 'domain adresse')
    expect(parts.filter((p) => p.hit).map((p) => p.text.toLowerCase())).toEqual(['domain', 'adresse'])
  })

  it('ignores one-letter queries', () => {
    expect(searchDocs(search, pages(), 'a')).toEqual([])
  })
})

describe('docs role filtering', () => {
  it('customers only see their pages, the glossary and the FAQ', () => {
    const ids = visiblePages(index.pages, false).map((p) => p.id)
    expect(ids).toContain('kunden/domain-verbinden')
    expect(ids).toContain('glossar')
    expect(ids.filter((i) => /^(admin|entwickler|betrieb|adr|contracts)\//.test(i))).toEqual([])
  })

  it('operators and developers see everything', () => {
    expect(visiblePages(index.pages, true)).toHaveLength(index.pages.length)
  })

  it('search results never leak pages hidden from customers', () => {
    const customerPages = visiblePages(index.pages, false)
    const hits = searchDocs(search, customerPages, 'Stripe', 20)
    expect(hits.every((h) => customerPages.some((p) => p.id === h.pageId))).toBe(true)
    expect(hits.map((h) => h.pageId)).not.toContain('admin/abrechnung-stripe')
  })

  it('groups pages in audience order', () => {
    const order = groupPages(index.pages).map((g) => g.id)
    expect(order.indexOf('kunden')).toBeLessThan(order.indexOf('admin'))
    expect(order.indexOf('admin')).toBeLessThan(order.indexOf('entwickler'))
  })
})

describe('docs UI', () => {
  beforeAll(async () => { await setLocale('de') })
  const app = (component: unknown, props: Record<string, unknown>) => {
    const a = createSSRApp({ render: () => h(component as never, props) })
    a.use(i18n)
    a.component('RouterLink', defineComponent({ props: { to: { type: String, default: '' } }, setup: (p, { slots }) => () => h('a', { href: p.to }, slots.default?.()) }))
    return a
  }

  it('the router serves /docs and /docs/:path', () => {
    const src = readFileSync(join(__dirname, '..', 'router.ts'), 'utf8')
    expect(src).toMatch(/'docs'\)/)
    expect(src).toMatch(/'docs\/:path\(\.\*\)'/)
  })

  it('DocsNav renders sections, titles, status badges and marks the current page', async () => {
    const html = await renderToString(app(DocsNav, { pages: visiblePages(index.pages, true), activeId: 'kunden/domain-verbinden' }))
    expect(html).toContain('Domain verbinden')
    expect(html).toContain('aria-current="page"')
    expect(html).toContain('Kunden')
    expect(html).toContain('Verfügbar')
    expect(html).toContain(docsUrl('glossar'))
  })

  it('DocsNav for customers has no operator sections', async () => {
    const html = await renderToString(app(DocsNav, { pages: visiblePages(index.pages, false), activeId: 'start' }))
    expect(html).not.toMatch(/>\s*Betreiber\s*</) // the operator SECTION heading; customer pages like "Betreiberzugriff" may use the word
    expect(html).not.toContain('Verträge')
    expect(html).toContain('Glossar')
  })

  it('DocsSearch exposes a combobox for assistive technology', async () => {
    const html = await renderToString(app(DocsSearch, { hits: [], query: '' }))
    expect(html).toContain('role="combobox"')
    expect(html).toContain('role="search"')
  })
})
