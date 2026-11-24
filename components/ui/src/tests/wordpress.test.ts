import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { asCards, CARD_LIMIT, hardeningCounts, isTab, siteName, siteTone, sortSites, updateCount, vulnerabilityCount, waitForJob, withUpdates, type WpInstall } from '../utils/wordpress'

const site = (over: Partial<WpInstall> = {}): WpInstall => ({
  id: '1', environmentId: 'e', serviceId: 's', path: '/var/www/html', version: '6.4.2', siteUrl: 'https://shop.example.com/', updateVersion: null,
  plugins: [], themes: [], updatesAvailable: { core: false, plugins: 0, themes: 0 }, vulnerabilityCounts: { critical: 0, high: 0, medium: 0, low: 0 }, hardening: [],
  summaryKey: { key: 'wordpress.summary.current' }, ...over,
} as WpInstall)

describe('WordPress toolkit states', () => {
  it('counts updates and vulnerabilities', () => {
    const s = site({ updatesAvailable: { core: true, plugins: 2, themes: 1 }, vulnerabilityCounts: { critical: 0, high: 1, medium: 2, low: 0 } })
    expect(updateCount(s)).toBe(4)
    expect(vulnerabilityCount(s)).toBe(3)
  })

  it('tones: serious vulnerability is danger, updates or small findings warn, nothing is ok', () => {
    expect(siteTone(site())).toBe('ok')
    expect(siteTone(site({ updatesAvailable: { core: false, plugins: 1, themes: 0 } }))).toBe('warn')
    expect(siteTone(site({ vulnerabilityCounts: { critical: 0, high: 0, medium: 1, low: 0 } }))).toBe('warn')
    expect(siteTone(site({ vulnerabilityCounts: { critical: 0, high: 1, medium: 0, low: 0 } }))).toBe('danger')
  })

  it('sorts the most urgent site first, then by name', () => {
    const urgent = site({ id: 'u', siteUrl: 'https://zeta.example.com', vulnerabilityCounts: { critical: 1, high: 0, medium: 0, low: 0 } })
    const calm = site({ id: 'c', siteUrl: 'https://alpha.example.com' })
    const warn = site({ id: 'w', siteUrl: 'https://beta.example.com', updatesAvailable: { core: true, plugins: 0, themes: 0 } })
    expect(sortSites([calm, warn, urgent]).map((s) => s.id)).toEqual(['u', 'w', 'c'])
  })

  it('shows cards for a few sites and a table beyond the limit', () => {
    expect(asCards(1)).toBe(true)
    expect(asCards(CARD_LIMIT)).toBe(true)
    expect(asCards(CARD_LIMIT + 1)).toBe(false)
  })

  it('names a site by its host and falls back to the path', () => {
    expect(siteName(site())).toBe('shop.example.com')
    expect(siteName(site({ siteUrl: '' }))).toBe('/var/www/html')
  })

  it('counts only fixable hardening checks and lists components with updates', () => {
    const s = site({
      hardening: [{ id: 'debug_off', status: 'ok', fixable: true }, { id: 'xmlrpc_disabled', status: 'fail', fixable: true }, { id: 'default_admin', status: 'fail', fixable: false }],
      plugins: [{ slug: 'a', name: 'A', version: '1', active: true, updateVersion: '2' }, { slug: 'b', name: 'B', version: '1', active: true, updateVersion: null }],
      themes: [{ slug: 't', name: 'T', version: '1', active: true, updateVersion: '1.1' }],
    })
    expect(hardeningCounts(s)).toEqual({ ok: 1, open: 1 })
    expect(withUpdates(s).map((u) => `${u.type}:${u.c.slug}`)).toEqual(['plugin:a', 'theme:t'])
  })

  it('knows its tabs', () => {
    expect(isTab('security')).toBe(true)
    expect(isTab('nope')).toBe(false)
  })

  it('waits for a job to end and returns the last state', async () => {
    const states = ['queued', 'running', 'succeeded']
    let n = 0
    const last = await waitForJob(async () => ({ status: states[Math.min(n++, 2)] }), 10, 1)
    expect(last.status).toBe('succeeded')
    expect(n).toBe(3)
  })
})

describe('WordPress i18n', () => {
  const dir = join(__dirname, '..', 'i18n', 'parts')
  const load = (l: string) => JSON.parse(readFileSync(join(dir, `wordpress.${l}.json`), 'utf8')) as Record<string, string>
  const de = load('de')

  it('has the same keys in all four languages and keeps every placeholder', () => {
    for (const l of ['en', 'fr', 'es']) {
      const other = load(l)
      expect(Object.keys(other).sort()).toEqual(Object.keys(de).sort())
      for (const [key, text] of Object.entries(de)) {
        const holes = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort()
        expect(holes(other[key]), `${l}: ${key}`).toEqual(holes(text))
      }
    }
  })

  it('explains every hardening check in plain words, with and without the simple wording', () => {
    for (const id of ['file_permissions', 'disallow_file_edit', 'xmlrpc_disabled', 'user_enumeration', 'config_protected', 'debug_off', 'default_admin', 'table_prefix']) {
      for (const part of ['title', 'what', 'what.simple', 'fix', 'fix.simple']) expect(de[`wordpress.hardening.${id}.${part}`], `${id}.${part}`).toBeTruthy()
    }
  })

  it('gives every form field a hint, help and example', () => {
    for (const field of ['install_title', 'install_user', 'install_locale', 'install_hardening', 'password_login', 'replace_search', 'replace_with', 'replace_tables']) {
      for (const part of ['hint', 'help', 'example']) expect(de[`wordpress.${field}_${part}`], `${field}_${part}`).toBeTruthy()
    }
  })

  it('does not clash with the keys of the other part files', () => {
    const seen = new Set<string>()
    for (const f of readdirSync(dir).filter((x) => x.endsWith('.de.json') && !x.startsWith('wordpress.'))) for (const k of Object.keys(JSON.parse(readFileSync(join(dir, f), 'utf8')))) seen.add(k)
    expect(Object.keys(de).filter((k) => seen.has(k))).toEqual([])
  })
})
