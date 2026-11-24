import type { S } from '@/api/types'

/** One bar of the usage charts: tokens in (a), tokens out (b) and the cost of the group. */
export interface UsageGroup { id: string; label: string; a: number; b: number; cost: number }

/** Sums usage rows by a key (model, customer, …), biggest first, cut to `limit`; unknown ids fall back to the id itself. */
export function groupUsage(rows: S['AiUsageRow'][], key: (r: S['AiUsageRow']) => string, name: (id: string) => string | undefined, limit = 12): UsageGroup[] {
  const map = new Map<string, UsageGroup>()
  for (const r of rows) {
    const id = key(r)
    const cur = map.get(id) ?? { id, label: name(id) ?? id, a: 0, b: 0, cost: 0 }
    cur.a += r.tokensIn
    cur.b += r.tokensOut
    cur.cost += r.costEur ?? 0
    map.set(id, cur)
  }
  return [...map.values()].sort((x, y) => y.a + y.b - (x.a + x.b)).slice(0, limit)
}

/** Euro amount with as many decimals as needed to not show small costs as 0 (cents above 1 €, up to 4 decimals below). */
export function formatEuro(value: number | null | undefined, locale = 'de'): string {
  const v = value ?? 0
  const digits = v === 0 || v >= 1 ? 2 : v >= 0.01 ? 3 : 4
  return new Intl.NumberFormat(locale, { style: 'currency', currency: 'EUR', minimumFractionDigits: 2, maximumFractionDigits: digits }).format(v)
}

/** Parses a price field ("3", "3,5", "") to a non-negative number or null (empty); NaN and negatives are invalid (undefined). */
export function parsePrice(text: string): number | null | undefined {
  const t = text.trim().replace(',', '.')
  if (t === '') return null
  const n = Number(t)
  return Number.isFinite(n) && n >= 0 ? n : undefined
}
