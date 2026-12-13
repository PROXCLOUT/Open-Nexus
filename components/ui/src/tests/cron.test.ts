import { describe, expect, it } from 'vitest'
import { PRESETS, checkSchedule, describeSchedule, nextRuns } from '../utils/cron'
import { accessAllowed, overrideState, overridesBody } from '../utils/access'
import { LIMIT_DEFAULTS, LIMIT_KEYS } from '../utils/limits'
import { visibleSections } from '../navContext'

const t = (key: string, p: Record<string, unknown> = {}) => `${key}:${Object.values(p).join(',')}`
const can = () => true

describe('cron schedules', () => {
  it('accepts the valid forms and refuses what the server refuses', () => {
    for (const ok of ['*/5 * * * *', '0 3 * * 1', '15,45 9-17 * * 1-5', '0 0 1 1 *']) expect(checkSchedule(ok)).toBe('ok')
    for (const bad of ['', '* * * * *', '0 0 * *', '@daily', '60 * * * *', '0 0 * * mon']) expect(checkSchedule(bad)).not.toBe('ok')
    expect(checkSchedule('*/2 * * * *')).toBe('too_frequent')
    expect(checkSchedule('0,3 * * * *')).toBe('too_frequent')
  })
  it('every preset is valid', () => { for (const p of PRESETS) expect(checkSchedule(p.schedule)).toBe('ok') })
  it('describes common schedules in words', () => {
    expect(describeSchedule('0 3 * * 1', t, 'de')).toBe('cron.h.weekly:Montag,03:00')
    expect(describeSchedule('*/15 * * * *', t, 'de')).toBe('cron.h.every_minutes:15')
    expect(describeSchedule('30 4 * * *', t, 'de')).toBe('cron.h.daily:04:30')
    expect(describeSchedule('0 3 1 * *', t, 'de')).toBe('cron.h.monthly:1,03:00')
    expect(describeSchedule('nonsense', t, 'de')).toBe('')
  })
  it('computes the next starts in the time zone of the schedule', () => {
    const from = new Date('2026-12-01T00:00:00Z')
    const runs = nextRuns('0 3 * * *', 'Europe/Berlin', 2, from)
    expect(runs.map((d) => d.toISOString())).toEqual(['2026-12-01T02:00:00.000Z', '2026-12-02T02:00:00.000Z'])
    expect(nextRuns('0 3 * * 1', 'UTC', 1, from)[0].toISOString()).toBe('2026-12-07T03:00:00.000Z')
    expect(nextRuns('bad', 'UTC')).toEqual([])
  })
})

describe('access switches', () => {
  it('missing switches count as on; operators are never restricted', () => {
    expect(accessAllowed(undefined, 'ssh')).toBe(true)
    expect(accessAllowed({ ssh: false }, 'ssh')).toBe(false)
    expect(accessAllowed({ ssh: false }, 'ssh', true)).toBe(true)
  })
  it('maps override states to the request body', () => {
    expect(overrideState({ cron: false }, 'cron')).toBe('off')
    expect(overrideState({ cron: null }, 'cron')).toBe('inherit')
    expect(overridesBody({ ssh: 'inherit', files: 'on', terminal: 'off', cron: 'inherit', externalDatabase: 'on', externalDatabaseAny: 'inherit', privateGit: 'inherit' })).toEqual({ ssh: null, files: true, terminal: false, cron: null, externalDatabase: true, externalDatabaseAny: null, privateGit: null })
  })
  it('hides sidebar sections whose switch is off', () => {
    const ids = (access: { files?: boolean; cron?: boolean }, operator = false) => visibleSections('environment', { can, simple: false, access, operator }).map((s) => s.id)
    expect(ids({ files: false, cron: false })).not.toContain('files')
    expect(ids({ files: false, cron: false })).not.toContain('cron')
    expect(ids({})).toContain('cron')
    expect(ids({ files: false }, true)).toContain('files')
  })
})

describe('cron limit', () => {
  it('maxCronJobs is a known limit with default 10', () => {
    expect(LIMIT_KEYS).toContain('maxCronJobs')
    expect(LIMIT_DEFAULTS.maxCronJobs).toBe(10)
  })
})
