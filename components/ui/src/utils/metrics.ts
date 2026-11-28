import type { S } from '@/api/types'

export type MetricName = S['MetricName']
export type RangeId = '1h' | '24h' | '7d' | '30d'
export const RANGES: RangeId[] = ['1h', '24h', '7d', '30d']
/** `[unixSeconds, value | null]` as delivered by `GET /metrics/series` */
export type Point = [number, number | null]

const UNITS_B = ['B', 'KB', 'MB', 'GB', 'TB']

/** Decimal-comma aware number formatting without a locale dependency in tests (callers pass the active locale). */
export function num(value: number, digits = 1, locale?: string): string {
  return new Intl.NumberFormat(locale, { maximumFractionDigits: digits }).format(value)
}

export function bytesText(value: number, locale?: string): string {
  let v = Math.abs(value)
  let i = 0
  while (v >= 1024 && i < UNITS_B.length - 1) { v /= 1024; i++ }
  return `${num(Math.sign(value) * v, v >= 100 || i === 0 ? 0 : 1, locale)} ${UNITS_B[i]}`
}

/** Value of a metric in its unit as short text (`37 %`, `1,2 GB`, `3,4 MB/s`, `120 ms`, `12 /s`). */
export function formatMetric(value: number | null | undefined, unit: string, locale?: string): string {
  if (value === null || value === undefined || Number.isNaN(value)) return '–'
  switch (unit) {
    case 'percent': return `${num(value, value < 10 ? 1 : 0, locale)} %`
    case 'bytes': return bytesText(value, locale)
    case 'bytes_per_second': return `${bytesText(value, locale)}/s`
    case 'per_second': return `${num(value, value < 10 ? 1 : 0, locale)} /s`
    case 'load': return num(value, 2, locale)
    case 'milliseconds': return `${num(value, 0, locale)} ms`
    default: return num(value, 0, locale)
  }
}

/** Relative change in percent between two values; null when it cannot be told (no base). */
export function deltaPct(current: number | null | undefined, previous: number | null | undefined): number | null {
  if (current == null || previous == null || previous === 0) return null
  return Math.round(((current - previous) / previous) * 1000) / 10
}

/** Combines several series of the same metric into one (sum or mean per timestamp; timestamps are aligned to the first series' grid). */
export function combine(series: Point[][], how: 'sum' | 'mean'): Point[] {
  const filled = series.filter((s) => s.length)
  if (!filled.length) return []
  if (filled.length === 1) return filled[0]
  const base = filled.reduce((a, b) => (b.length > a.length ? b : a))
  const maps = filled.map((s) => new Map(s.map(([t, v]) => [t, v])))
  const step = base.length > 1 ? base[1][0] - base[0][0] : 1
  return base.map(([t]) => {
    const values: number[] = []
    for (const m of maps) {
      // exact hit, else the nearest sample within one step
      let v = m.get(t)
      if (v === undefined) for (let d = 1; d <= step && v === undefined; d++) v = m.get(t - d) ?? m.get(t + d)
      if (v !== null && v !== undefined) values.push(v)
    }
    if (!values.length) return [t, null] as Point
    const sum = values.reduce((a, b) => a + b, 0)
    return [t, how === 'sum' ? sum : sum / values.length] as Point
  })
}

export function summarize(points: Point[]): { current: number | null; min: number | null; max: number | null; avg: number | null } {
  const v = points.map((p) => p[1]).filter((x): x is number => x !== null)
  if (!v.length) return { current: null, min: null, max: null, avg: null }
  return { current: v[v.length - 1], min: Math.min(...v), max: Math.max(...v), avg: v.reduce((a, b) => a + b, 0) / v.length }
}

/** Status of a percentage against warn/critical thresholds */
export function levelFor(pct: number | null | undefined, warn: number, critical: number): 'ok' | 'warning' | 'critical' | 'unknown' {
  if (pct == null) return 'unknown'
  return pct >= critical ? 'critical' : pct >= warn ? 'warning' : 'ok'
}
