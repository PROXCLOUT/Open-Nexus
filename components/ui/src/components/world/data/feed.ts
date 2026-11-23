import type { LiveEvent } from './model'
import { kindOfEvent } from './model'

export interface FeedRow { key: string; id: string; event: LiveEvent; /** >1: burst summary of equal events */ count: number; at: number }
export const FEED_MAX = 300
const BURST_MS = 5_000

const sameSource = (a: LiveEvent, b: LiveEvent) =>
  a.type === b.type && (a.ruleId ?? '') === (b.ruleId ?? '') && (a.origin?.country ?? '') === (b.origin?.country ?? '') && (a.origin?.asn ?? 0) === (b.origin?.asn ?? 0) && (a.target?.id ?? '') === (b.target?.id ?? '')

/** Pure: puts an event at the top; equal events within 5 s collapse into one row with a count (bursts as summaries). */
export function pushEvent(rows: FeedRow[], id: string, ev: LiveEvent, now: number): FeedRow[] {
  if (ev.type === 'heartbeat') return rows
  const head = rows[0]
  if (head && ev.type !== 'summary' && sameSource(head.event, ev) && now - head.at <= BURST_MS) {
    const merged: FeedRow = { ...head, id, count: head.count + 1, at: now, event: { ...head.event, time: ev.time } }
    return [merged, ...rows.slice(1)]
  }
  const row: FeedRow = { key: `${id}:${rows.length}:${now}`, id, event: ev, count: ev.type === 'summary' ? ev.count ?? 1 : 1, at: now }
  return [row, ...rows].slice(0, FEED_MAX)
}

export interface FeedFilter { kinds: string[]; minSeverity: 'info' | 'warning' | 'critical'; serverId: string | null; q: string }
const RANK = { info: 0, warning: 1, critical: 2 }

export function matchesFeed(row: FeedRow, f: FeedFilter, serverOf?: (topoId: string) => string | undefined): boolean {
  const e = row.event
  if (RANK[e.severity] < RANK[f.minSeverity]) return false
  const k = kindOfEvent(e.type)
  if (f.kinds.length && k && !f.kinds.includes(k) && e.type !== 'summary') return false
  if (f.serverId && e.target && serverOf) {
    const tid = e.target.type === 'node' ? `server:${e.target.id}` : `${e.target.type}:${e.target.id}`
    if (serverOf(tid) !== f.serverId) return false
  }
  const q = f.q.trim().toLowerCase()
  if (q) {
    const hay = `${e.target?.label ?? ''} ${e.origin?.country ?? ''} ${e.origin?.asn ?? ''} ${e.ruleId ?? ''} ${e.messageKey ?? ''}`.toLowerCase()
    if (!hay.includes(q)) return false
  }
  return true
}
