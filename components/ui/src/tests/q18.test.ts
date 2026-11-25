import { describe, expect, it } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { HUB, entryAvailable } from '../settings/registry'
import { certificateDays, certificateTone, isRenewable } from '../utils/certificates'
import { describeCondition } from '../utils/alerts'
import { formatMB } from '../utils/databases'

const SRC = join(__dirname, '..')
const bundle = (lang: string): Record<string, string> => {
  const out: Record<string, string> = JSON.parse(readFileSync(join(SRC, 'i18n', `${lang}.json`), 'utf8'))
  for (const f of readdirSync(join(SRC, 'i18n', 'parts')).filter((x) => x.endsWith(`.${lang}.json`))) Object.assign(out, JSON.parse(readFileSync(join(SRC, 'i18n', 'parts', f), 'utf8')))
  return out
}
const [de, en, fr, es] = ['de', 'en', 'fr', 'es'].map(bundle) as [Record<string, string>, Record<string, string>, Record<string, string>, Record<string, string>]

const NOW = Date.parse('2026-12-01T00:00:00Z')
const day = 86_400_000

describe('certificate helpers', () => {
  it('counts the days until expiry', () => {
    expect(certificateDays({ notAfter: new Date(NOW + 10 * day).toISOString() }, NOW)).toBe(10)
    expect(certificateDays({ notAfter: new Date(NOW - 2 * day).toISOString() }, NOW)).toBe(-2)
    expect(certificateDays({ notAfter: null }, NOW)).toBeNull()
  })
  it('colours failed and expiring certificates', () => {
    expect(certificateTone({ status: 'failed', notAfter: null, issuer: 'letsencrypt' }, NOW)).toBe('danger')
    expect(certificateTone({ status: 'issued', notAfter: new Date(NOW + 5 * day).toISOString(), issuer: 'letsencrypt' }, NOW)).toBe('warn')
    expect(certificateTone({ status: 'issued', notAfter: new Date(NOW + 60 * day).toISOString(), issuer: 'letsencrypt' }, NOW)).toBe('ok')
    expect(certificateTone({ status: 'pending', notAfter: null, issuer: 'letsencrypt' }, NOW)).toBe('neutral')
  })
  it('offers renewal only where the platform can renew', () => {
    expect(isRenewable({ issuer: 'letsencrypt', status: 'failed' })).toBe(true)
    expect(isRenewable({ issuer: 'custom', status: 'issued' })).toBe(false)
    expect(isRenewable({ issuer: 'letsencrypt', status: 'renewing' })).toBe(false)
  })
})

describe('alert and database helpers', () => {
  const t = (key: string, p: Record<string, unknown> = {}) => `${key}:${Object.values(p).join(',')}`
  it('describes the condition of a rule in words', () => {
    expect(describeCondition({ kind: 'metric', metric: 'cpu', operator: 'gt', threshold: 90, forSeconds: 300, count: 1 }, t)).toBe('alertops.cond.metric:alertops.metric.cpu:,alertops.cond.above:,90,5')
    expect(describeCondition({ kind: 'event', eventKey: 'waf.*', count: 3, withinSeconds: 600, forSeconds: 300 }, t)).toBe('alertops.cond.event:waf.*,3,10')
    expect(describeCondition({ kind: 'monitor', forSeconds: 300, count: 1 }, t)).toBe('alertops.cond.monitor:')
    expect(describeCondition(undefined, t)).toBe('–')
  })
  it('formats sizes', () => {
    expect(formatMB(512, 'en')).toBe('512 MB')
    expect(formatMB(1536, 'en')).toBe('1.5 GB')
    expect(formatMB(1536, 'de')).toBe('1,5 GB')
  })
})

describe('hub tiles that used to say "Bald verfügbar"', () => {
  // the route names of the panel (router.ts creates a browser history on import, so the file is read instead)
  const names = new Set([...readFileSync(join(SRC, 'router.ts'), 'utf8').matchAll(/named\('([\w-]+)'/g)].map((m) => m[1]))
  const router = { hasRoute: (n: string) => names.has(n) }
  it('Zertifikate, Alarme and Datenbanken have a page now', () => {
    for (const id of ['certificates', 'alerts', 'databases']) {
      const entry = HUB.find((e) => e.id === id)
      expect(entry, id).toBeTruthy()
      expect(entryAvailable(entry!, router), id).toBe(true)
    }
  })
})

describe('texts of the new pages exist in every language', () => {
  const prefixes = ['certops.', 'alertops.', 'dbops.', 'cc.lage.quiet_', 'settings.backups.downloadLimitMB.', 'download.', 'evidence.not_downloadable', 'security.live_limit', 'security.ip_reason_required', 'security.situation_report_']
  const keysOf = (b: Record<string, string>) => Object.keys(b).filter((k) => prefixes.some((p) => k.startsWith(p))).sort()
  it('de, en, fr and es have the same keys', () => {
    const base = keysOf(de)
    expect(base.length).toBeGreaterThan(100)
    expect(keysOf(en)).toEqual(base)
    expect(keysOf(fr)).toEqual(base)
    expect(keysOf(es)).toEqual(base)
  })
  it('every setting field has label, hint, help and example', () => {
    for (const part of ['label', 'hint', 'help', 'example']) expect(de[`settings.backups.downloadLimitMB.${part}`]).toBeTruthy()
  })
  it('placeholders match between the languages', () => {
    const ph = (s: string) => (s.match(/\{\w+\}/g) ?? []).sort().join()
    for (const k of keysOf(de)) for (const other of [en, fr, es]) expect(ph(other[k]), k).toBe(ph(de[k]))
  })
})
