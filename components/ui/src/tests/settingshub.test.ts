import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { HUB, HUB_GROUPS, entryAvailable, searchHub, visibleEntries } from '../settings/registry'
import { combine, deltaPct, formatMetric, levelFor } from '../utils/metrics'

const SRC = join(__dirname, '..')
const de: Record<string, string> = {}
for (const f of readdirSync(join(SRC, 'i18n', 'parts')).filter((x) => x.endsWith('.de.json'))) Object.assign(de, JSON.parse(readFileSync(join(SRC, 'i18n', 'parts', f), 'utf8')))
const text = (k: string) => de[k] ?? ''

describe('settings registry', () => {
  it('has unique ids, known groups and texts for every entry', () => {
    expect(new Set(HUB.map((e) => e.id)).size).toBe(HUB.length)
    for (const e of HUB) {
      expect(HUB_GROUPS).toContain(e.group)
      expect(text(e.titleKey), e.titleKey).not.toBe('')
      expect(text(e.descKey), e.descKey).not.toBe('')
    }
  })
  it('shows entries without an existing route as unavailable', () => {
    const router = { hasRoute: (n: string) => n === 'system-utilization' }
    expect(entryAvailable(HUB.find((e) => e.id === 'utilization')!, router)).toBe(true)
    expect(entryAvailable(HUB.find((e) => e.id === 'waf')!, router)).toBe(false)
  })
  it('filters by capability', () => {
    expect(visibleEntries(() => false).every((e) => e.capabilities.includes('authenticated'))).toBe(true)
    expect(visibleEntries(() => true).length).toBe(HUB.length)
  })
  it('searches titles, keywords and individual setting keys', () => {
    const all = visibleEntries(() => true)
    expect(searchHub('modsecurity', all, [], text).entries.map((e) => e.id)).toContain('waf')
    expect(searchHub('fail2ban', all, [], text).entries.map((e) => e.id)).toContain('ips')
    const fields = [{ section: 'general', path: 'timezone', labelKey: 'settings.general.timezone.label', hintKey: 'settings.general.timezone.hint' }]
    expect(searchHub('timezone', all, fields, text).fields[0]?.entry.section).toBe('general')
    expect(searchHub('', all, [], text).entries.length).toBe(all.length)
  })
})

describe('metric helpers', () => {
  it('formats units', () => {
    expect(formatMetric(37.4, 'percent', 'en')).toBe('37 %')
    expect(formatMetric(1536, 'bytes', 'en')).toBe('1.5 KB')
    expect(formatMetric(null, 'percent')).toBe('–')
  })
  it('computes delta and status', () => {
    expect(deltaPct(110, 100)).toBe(10)
    expect(deltaPct(1, 0)).toBeNull()
    expect(levelFor(85, 80, 95)).toBe('warning')
    expect(levelFor(96, 80, 95)).toBe('critical')
  })
  it('combines series by summing aligned points', () => {
    expect(combine([[[0, 1], [10, 2]], [[0, 3], [10, null]]], 'sum')).toEqual([[0, 4], [10, 2]])
  })
})
