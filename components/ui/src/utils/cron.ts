/**
 * Cron schedules (five numeric fields: minute hour day-of-month month day-of-week), the rules of the server (`cron.set`):
 * numbers, lists, ranges and steps only, at least 5 minutes between two starts. Pure functions, no Vue, no API.
 */

export const MIN_INTERVAL_MINUTES = 5
const RANGES: [number, number][] = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]]

export type ScheduleCheck = 'ok' | 'invalid' | 'too_frequent'

/** Expands one field to its values; `null` when the field is not valid. */
export function expandField(field: string, index: number): number[] | null {
  const [lo, hi] = RANGES[index]
  if (!/^[0-9*/,-]{1,60}$/.test(field)) return null
  const set = new Set<number>()
  for (const raw of field.split(',')) {
    let part = raw
    let step = 1
    if (part.includes('/')) {
      const [p, s] = part.split('/')
      if (!/^\d+$/.test(s) || Number(s) < 1) return null
      part = p
      step = Number(s)
    }
    let from = lo
    let to = hi
    if (part === '*') { /* whole range */ } else if (part.includes('-')) {
      const [a, b] = part.split('-')
      if (!/^\d+$/.test(a) || !/^\d+$/.test(b) || Number(a) > Number(b)) return null
      from = Number(a)
      to = Number(b)
    } else {
      if (!/^\d+$/.test(part)) return null
      from = Number(part)
      to = step === 1 ? from : hi
    }
    if (from < lo || to > hi) return null
    for (let v = from; v <= to; v += step) set.add(v)
  }
  return set.size ? [...set].sort((a, b) => a - b) : null
}

export function normalize(expr: string): string {
  return expr.trim().replace(/\s+/g, ' ')
}

export function checkSchedule(expr: string): ScheduleCheck {
  const parts = normalize(expr).split(' ')
  if (parts.length !== 5) return 'invalid'
  const fields = parts.map((p, i) => expandField(p, i))
  if (fields.some((f) => f === null)) return 'invalid'
  const minutes = fields[0] as number[]
  if (minutes.length > 1) {
    for (let i = 0; i < minutes.length; i++) {
      const gap = (minutes[(i + 1) % minutes.length] - minutes[i] + 60) % 60
      if (gap < MIN_INTERVAL_MINUTES) return 'too_frequent'
    }
  }
  return 'ok'
}

export interface Preset { id: string; schedule: string }

/** Common schedules (the form offers them as one click; every one passes `checkSchedule`). */
export const PRESETS: Preset[] = [
  { id: 'every5', schedule: '*/5 * * * *' },
  { id: 'every15', schedule: '*/15 * * * *' },
  { id: 'hourly', schedule: '0 * * * *' },
  { id: 'daily3', schedule: '0 3 * * *' },
  { id: 'weekly', schedule: '0 3 * * 1' },
  { id: 'monthly', schedule: '0 3 1 * *' },
]

const pad = (n: number) => String(n).padStart(2, '0')

type T = (key: string, params?: Record<string, unknown>) => string

/** Weekday name (0 = Sunday .. 6) in the given language. */
export function weekdayName(d: number, locale: string): string {
  // 2023-01-01 was a Sunday
  return new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2023, 0, 1 + (d % 7))))
}

function list(values: string[], locale: string): string {
  try { return new Intl.ListFormat(locale, { style: 'long', type: 'conjunction' }).format(values) } catch { return values.join(', ') }
}

/** "jeden Montag um 03:00": a sentence for the schedule; schedules without a simple wording are spelled out field by field. */
export function describeSchedule(expr: string, t: T, locale: string): string {
  if (checkSchedule(expr) === 'invalid') return ''
  const [m, h, dom, mon, dow] = normalize(expr).split(' ')
  const f = (x: string, i: number) => expandField(x, i) as number[]
  const mins = f(m, 0)
  const hours = f(h, 1)
  const time = mins.length === 1 && hours.length === 1 ? `${pad(hours[0])}:${pad(mins[0])}` : ''
  const everyDay = dom === '*' && mon === '*' && dow === '*'
  const stepOf = (x: string) => /^\*\/(\d+)$/.exec(x)?.[1]
  if (h === '*' && everyDay) {
    const s = stepOf(m)
    if (s) return t('cron.h.every_minutes', { n: s })
    if (mins.length === 1) return t('cron.h.hourly', { minute: pad(mins[0]) })
  }
  if (stepOf(h) && mins.length === 1 && everyDay) return t('cron.h.every_hours', { n: stepOf(h)!, minute: pad(mins[0]) })
  if (time && everyDay) return t('cron.h.daily', { time })
  if (time && dom === '*' && mon === '*' && dow !== '*') {
    const days = [...new Set(f(dow, 4).map((d) => d % 7))].sort((a, b) => a - b)
    return t('cron.h.weekly', { days: list(days.map((d) => weekdayName(d, locale)), locale), time })
  }
  if (time && mon === '*' && dow === '*' && dom !== '*') return t('cron.h.monthly', { days: f(dom, 2).join(', '), time })
  return t('cron.h.fields', { minute: m, hour: h, day: dom, month: mon, weekday: dow })
}

/** Offset of a time zone from UTC at an instant, in minutes. */
export function tzOffsetMinutes(at: Date, timeZone: string): number {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric' }).formatToParts(at)
  const g = (type: string) => Number(parts.find((p) => p.type === type)?.value)
  const asUtc = Date.UTC(g('year'), g('month') - 1, g('day'), g('hour'), g('minute'), g('second'))
  return Math.round((asUtc - Math.floor(at.getTime() / 1000) * 1000) / 60000)
}

/** The next `count` start times after `from` (wall clock of `timeZone`; searches one year ahead). */
export function nextRuns(expr: string, timeZone: string, count = 3, from: Date = new Date()): Date[] {
  if (checkSchedule(expr) !== 'ok') return []
  const [m, h, dom, mon, dow] = normalize(expr).split(' ')
  const mins = expandField(m, 0)!
  const hours = expandField(h, 1)!
  const doms = new Set(expandField(dom, 2)!)
  const months = new Set(expandField(mon, 3)!)
  const dows = new Set(expandField(dow, 4)!.map((d) => d % 7))
  const out: Date[] = []
  try {
    for (let day = 0; day < 400 && out.length < count; day++) {
      const probe = new Date(from.getTime() + day * 86_400_000)
      const offset = tzOffsetMinutes(probe, timeZone)
      const local = new Date(probe.getTime() + offset * 60_000)
      const y = local.getUTCFullYear()
      const mo = local.getUTCMonth()
      const d = local.getUTCDate()
      const dayOk = dom !== '*' && dow !== '*' ? doms.has(d) || dows.has(local.getUTCDay()) : doms.has(d) && dows.has(local.getUTCDay())
      if (!months.has(mo + 1) || !dayOk) continue
      for (const hh of hours) {
        for (const mm of mins) {
          const instant = new Date(Date.UTC(y, mo, d, hh, mm) - offset * 60_000)
          if (instant > from && out.length < count) out.push(instant)
        }
      }
    }
  } catch { return [] }
  return out.sort((a, b) => a.getTime() - b.getTime()).slice(0, count)
}
