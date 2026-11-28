import type { S } from '@/api/types'

export type MonLevel = S['MonitoringRow']['level']
export type MonRow = S['MonitoringRow']
export type MonMetric = 'cpu' | 'memory' | 'disk' | 'net_in' | 'net_out' | 'requests'
export type SortKey = 'name' | MonMetric | 'share'

export const MON_LEVELS: MonLevel[] = ['customer', 'subscription', 'project', 'environment', 'service']
export const MON_METRICS: MonMetric[] = ['cpu', 'memory', 'disk', 'net_in', 'net_out', 'requests']
export const MON_UNITS: Record<MonMetric, string> = { cpu: 'percent', memory: 'bytes', disk: 'bytes', net_in: 'bytes_per_second', net_out: 'bytes_per_second', requests: 'per_second' }

/** One step of the drill-down path: the row that was opened (its children are the next level). */
export interface Crumb { level: MonLevel; id: string; label: string }

export function childLevel(level: MonLevel): MonLevel | null {
  const i = MON_LEVELS.indexOf(level)
  return i >= 0 && i < MON_LEVELS.length - 1 ? MON_LEVELS[i + 1] : null
}

/** The level shown for a drill-down path (empty path = customers). */
export function levelOfPath(path: Crumb[]): MonLevel {
  return path.length ? (childLevel(path[path.length - 1].level) ?? 'service') : 'customer'
}

/** Current value of a metric of a row, `null` when it is not measured (no edge data, per-service disk). */
export function valueOf(row: MonRow, metric: MonMetric): number | null {
  return row.metrics[metric]?.current ?? null
}

/** Value of a column; the share column is the share of the whole server of the focus metric. */
export function sortValue(row: MonRow, key: SortKey, focus: MonMetric): number | string | null {
  if (key === 'name') return row.label.toLocaleLowerCase()
  if (key === 'share') return row.metrics[focus]?.pctOfServer ?? null
  return valueOf(row, key)
}

/** Sorts a copy; rows without a value always go last, regardless of the direction. Ties keep the name order. */
export function sortRows(rows: MonRow[], key: SortKey, dir: 'asc' | 'desc', focus: MonMetric): MonRow[] {
  const sign = dir === 'asc' ? 1 : -1
  return [...rows].sort((a, b) => {
    const x = sortValue(a, key, focus)
    const y = sortValue(b, key, focus)
    if (x === null && y === null) return a.label.localeCompare(b.label)
    if (x === null) return 1
    if (y === null) return -1
    const c = typeof x === 'string' ? x.localeCompare(String(y)) : (x as number) - (y as number)
    return c !== 0 ? c * sign : a.label.localeCompare(b.label)
  })
}

/** Case-insensitive match on the name and the parents (customer, subscription, ...) of a row. */
export function filterRows(rows: MonRow[], text: string): MonRow[] {
  const q = text.trim().toLocaleLowerCase()
  if (!q) return rows
  return rows.filter((r) => [r.label, ...r.context].some((s) => s.toLocaleLowerCase().includes(q)))
}

/** Sparkline values: gaps (`null`) are drawn as the previous value so the line stays continuous. */
export function sparkValues(row: MonRow, metric: MonMetric): number[] {
  const out: number[] = []
  for (const v of row.metrics[metric]?.sparkline ?? []) out.push(v ?? out[out.length - 1] ?? 0)
  return out
}

function cell(v: string | number | null): string {
  if (v === null || v === undefined) return ''
  const s = String(v)
  // quotes, separators and line breaks; a leading = + - @ would be a formula in a spreadsheet, so it is defused
  const safe = /^[=+\-@\t\r]/.test(s) && Number.isNaN(Number(s)) ? `'${s}` : s
  return /[";\n\r,]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe
}

export const CSV_HEADER = [
  'level', 'name', 'path', 'pending_deletion', 'cpu_percent', 'cpu_server_percent', 'memory_bytes', 'memory_limit_bytes', 'memory_server_percent',
  'disk_bytes', 'disk_limit_bytes', 'disk_server_percent', 'net_in_bytes_per_s', 'net_out_bytes_per_s', 'requests_per_s',
]

/** CSV of the shown rows (raw numbers in their base units, `.` as decimal separator, UTF-8). Deleted rows are marked, not mixed in silently. */
export function toCsv(rows: MonRow[]): string {
  const lines = [CSV_HEADER.join(',')]
  const round = (v: number | null | undefined) => (v === null || v === undefined ? null : Math.round(v * 100) / 100)
  for (const r of rows) {
    const m = r.metrics
    lines.push([
      r.level, r.label, r.context.join(' / '), r.pendingDeletion ? 'yes' : 'no',
      round(m.cpu?.current), m.cpu?.pctOfServer ?? null,
      round(m.memory?.current), m.memory?.limit ?? null, m.memory?.pctOfServer ?? null,
      round(m.disk?.current), m.disk?.limit ?? null, m.disk?.pctOfServer ?? null,
      round(m.net_in?.current), round(m.net_out?.current), round(m.requests?.current),
    ].map(cell).join(','))
  }
  return `${lines.join('\n')}\n`
}

/** Starts a download of text in the browser (CSV export). */
export function downloadText(name: string, text: string, type = 'text/csv;charset=utf-8'): void {
  const url = URL.createObjectURL(new Blob(['﻿', text], { type }))
  const a = document.createElement('a')
  a.href = url
  a.download = name
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}
