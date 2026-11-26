import { describe, expect, it } from 'vitest'
import { ageParts, changedFields, formatAge, formatSize, isHostname, maxDayTotal, reasonLabel, settingsPatch, sharePercent, spamTotals } from '../utils/mailadmin'

describe('reasonLabel', () => {
  const tr = (k: string) => `T:${k}`
  it('maps known codes', () => expect(reasonLabel('greylisted', tr)).toBe('T:mailadmin.reason.greylisted'))
  it('falls back to the code', () => expect(reasonLabel('weird_code', tr)).toBe('weird_code'))
  it('dash when empty', () => expect(reasonLabel(null, tr)).toBe('–'))
})

describe('formatSize / formatAge', () => {
  it('formats bytes', () => {
    expect(formatSize(512)).toBe('512 B')
    expect(formatSize(1536, 'en')).toBe('1.5 KB')
    expect(formatSize(1536, 'de')).toBe('1,5 KB')
    expect(formatSize(null)).toBe('–')
  })
  it('picks the unit', () => {
    expect(ageParts(45)).toEqual({ unit: 's', value: 45 })
    expect(ageParts(720)).toEqual({ unit: 'm', value: 12 })
    expect(ageParts(3 * 3600 + 5)).toEqual({ unit: 'h', value: 3 })
    expect(ageParts(2 * 86400)).toEqual({ unit: 'd', value: 2 })
    expect(formatAge(720, { s: 's', m: 'Min.', h: 'Std.', d: 'Tage' })).toBe('12 Min.')
    expect(formatAge(undefined, { s: 's', m: 'm', h: 'h', d: 'd' })).toBe('–')
  })
})

describe('changedFields', () => {
  const a = { quota: 1024, greylisting: false, spam: { level: 'balanced', days: 14 }, list: [1] }
  it('returns only changed, nested too', () => {
    expect(changedFields(a, { ...a, spam: { level: 'strict', days: 14 } })).toEqual({ spam: { level: 'strict' } })
    expect(changedFields(a, { ...a, quota: 2048 })).toEqual({ quota: 2048 })
    expect(changedFields(a, structuredClone(a))).toEqual({})
  })
  it('settingsPatch adds version or null', () => {
    expect(settingsPatch(a, { ...a, greylisting: true }, 7)).toEqual({ greylisting: true, version: 7 })
    expect(settingsPatch(a, { ...a }, 7)).toBeNull()
  })
})

describe('spam stats', () => {
  const days = [{ date: '2026-01-01', ham: 90, spam: 9, virus: 1 }, { date: '2026-01-02', ham: 50, spam: 50, virus: 0 }]
  it('sums and shares', () => {
    const t = spamTotals(days)
    expect(t).toEqual({ ham: 140, spam: 59, virus: 1, total: 200 })
    expect(sharePercent(t.spam, t.total)).toBe(29.5)
    expect(sharePercent(1, 0)).toBe(0)
    expect(maxDayTotal(days)).toBe(100)
  })
})

describe('isHostname', () => {
  it('validates', () => {
    expect(isHostname('mail.example.com')).toBe(true)
    expect(isHostname('nohost')).toBe(false)
  })
})

describe('webmail address texts', () => {
  const parts = import.meta.glob('../i18n/parts/mailadmin.*.json', { eager: true, import: 'default' }) as Record<string, Record<string, string>>
  it('hint and example name the documented placeholder <DOMAIN> in all languages', () => {
    const langs = Object.keys(parts)
    expect(langs).toHaveLength(4)
    for (const f of langs) {
      expect(parts[f]['mailadmin.settings.wm_url_hint'], f).toContain('<DOMAIN>')
      expect(parts[f]['mailadmin.settings.wm_url_example'], f).toBe('webmail.<DOMAIN>')
      for (const k of ['wm_resolved', 'wm_resolved_help', 'wm_resolved_none']) expect(parts[f][`mailadmin.settings.${k}`], `${f} ${k}`).toBeTruthy()
    }
  })
})
