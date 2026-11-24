import type MiniSearch from 'minisearch'

/** Shape of public/docs/index.json (written by scripts/build-docs.mjs). */
export interface DocHeading { level: number; slug: string; text: string }
export interface DocSection { slug: string; heading: string; level: number; start: number; end: number }
export type DocStatus = 'available' | 'wip' | 'planned' | 'info'
export interface DocPage {
  id: string
  title: string
  summary: string
  section: string
  audience: string
  /** Visible to customers (their own pages, glossary, FAQ). */
  customer: boolean
  status: DocStatus | null
  stand: string
  path: string
  headings: DocHeading[]
  text: string
  sections: DocSection[]
  html: string
}
export interface DocsIndex { sections: { id: string; title: string }[]; pages: DocPage[] }

export interface DocHit {
  key: string
  pageId: string
  slug: string
  title: string
  heading: string
  /** Snippet split into plain/highlighted parts (rendered as text, never as HTML). */
  parts: { text: string; hit: boolean }[]
}

/** Section order in the tree. Unknown sections are appended. */
export const SECTION_ORDER = ['start', 'kunden', 'admin', 'entwickler', 'betrieb', 'referenz', 'vertraege', 'entscheidungen']

/** Customers see their own pages plus glossary and FAQ; operators and developers see everything. */
export function visiblePages(pages: DocPage[], technical: boolean): DocPage[] {
  return technical ? pages : pages.filter((p) => p.customer)
}

export function groupPages(pages: DocPage[]): { id: string; pages: DocPage[] }[] {
  const ids = [...new Set([...SECTION_ORDER, ...pages.map((p) => p.section)])]
  return ids.map((id) => ({ id, pages: pages.filter((p) => p.section === id) })).filter((g) => g.pages.length)
}

const MINI_OPTIONS = {
  fields: ['title', 'heading', 'body'],
  storeFields: ['page', 'slug'],
  idField: 'key',
  searchOptions: { boost: { title: 3, heading: 2 }, prefix: true, fuzzy: 0.15, combineWith: 'AND' as const },
}

/** MiniSearch is loaded here, not at start: it is only needed once docs are searched. */
export async function loadSearch(json: string | object): Promise<MiniSearch> {
  const { default: MiniSearch } = await import('minisearch')
  return MiniSearch.loadJSON(typeof json === 'string' ? json : JSON.stringify(json), MINI_OPTIONS)
}

function terms(query: string): string[] {
  return query.toLowerCase().split(/[\s,.;:!?()"'„“]+/).filter((t) => t.length > 1)
}

/** Cuts ~140 characters around the first query term and marks the matches. */
export function snippet(text: string, query: string, width = 140): { text: string; hit: boolean }[] {
  const ts = terms(query)
  const lower = text.toLowerCase()
  let at = -1
  for (const t of ts) {
    const i = lower.indexOf(t)
    if (i >= 0 && (at < 0 || i < at)) at = i
  }
  const from = Math.max(0, at < 0 ? 0 : at - 40)
  let slice = text.slice(from, from + width).replace(/\s+/g, ' ')
  if (from > 0) slice = `…${slice}`
  if (from + width < text.length) slice = `${slice}…`
  if (!ts.length) return [{ text: slice, hit: false }]
  const re = new RegExp(`(${ts.map((t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})`, 'gi')
  return slice.split(re).map((p, i) => ({ text: p, hit: i % 2 === 1 })).filter((p) => p.text)
}

export function searchDocs(ms: MiniSearch, pages: DocPage[], query: string, limit = 8): DocHit[] {
  if (query.trim().length < 2) return []
  const byId = new Map(pages.map((p) => [p.id, p]))
  const hits: DocHit[] = []
  for (const r of ms.search(query)) {
    const page = byId.get(r.page as string)
    if (!page) continue // page not visible for this role
    const sec = page.sections.find((s) => s.slug === r.slug)
    const body = sec ? page.text.slice(sec.start, sec.end) : page.summary
    hits.push({ key: r.id as string, pageId: page.id, slug: r.slug as string, title: page.title, heading: sec?.heading ?? '', parts: snippet(body, query) })
    if (hits.length >= limit) break
  }
  return hits
}

export const docsUrl = (pageId: string, slug = '') => `/docs/${pageId}${slug ? `#${slug}` : ''}`

export interface Fetched { ok: boolean; text(): Promise<string> }
let cache: Promise<{ index: DocsIndex; search: MiniSearch }> | null = null
const baseUrl = () => (typeof import.meta !== 'undefined' && import.meta.env?.BASE_URL) || '/'
export const docsAsset = (file: string) => `${baseUrl()}docs/${file}`

/** Loads index and search index once (static files from the build, offline-capable). */
export function loadDocs(fetcher: (url: string) => Promise<Fetched> = (u) => fetch(u)): Promise<{ index: DocsIndex; search: MiniSearch }> {
  cache ??= (async () => {
    const [a, b] = await Promise.all([fetcher(docsAsset('index.json')), fetcher(docsAsset('search.json'))])
    if (!a.ok || !b.ok) throw new Error('docs unavailable')
    return { index: JSON.parse(await a.text()) as DocsIndex, search: await loadSearch(await b.text()) }
  })().catch((e) => {
    cache = null
    throw e
  })
  return cache
}

/**
 * Command provider for the command palette (Ctrl+K): docs pages matching `query`.
 * `technical` mirrors useAuth().isTechnical (customers only get their pages).
 */
export async function docsCommands(query: string, technical: boolean, limit = 5): Promise<{ id: string; title: string; subtitle: string; to: string }[]> {
  const { index, search } = await loadDocs()
  const pages = visiblePages(index.pages, technical)
  return searchDocs(search, pages, query, limit).map((h) => ({ id: `docs:${h.key}`, title: h.title, subtitle: h.heading, to: docsUrl(h.pageId, h.slug) }))
}
