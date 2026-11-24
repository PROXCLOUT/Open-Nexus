import { describe, expect, it } from 'vitest'
import { formatEuro, groupUsage, parsePrice } from '../utils/aiusage'
import type { S } from '../api/types'

const row = (o: Partial<S['AiUsageRow']>): S['AiUsageRow'] => ({ customerId: 'c1', modelId: 'm1', purpose: 'assistant', requests: 1, tokensIn: 10, tokensOut: 5, costEur: 0, subscriptionId: null, ...o })

describe('groupUsage', () => {
  it('sums by key, sorts by total tokens and names the groups', () => {
    const rows = [row({ modelId: 'a', tokensIn: 10, tokensOut: 0, costEur: 0.5 }), row({ modelId: 'b', tokensIn: 100, tokensOut: 50, costEur: 2 }), row({ modelId: 'a', purpose: 'api', tokensIn: 20, tokensOut: 5, costEur: 0.25 })]
    const groups = groupUsage(rows, (r) => r.modelId, (id) => (id === 'a' ? 'Alpha' : undefined))
    expect(groups.map((g) => g.label)).toEqual(['b', 'Alpha'])
    expect(groups[1]).toMatchObject({ a: 30, b: 5, cost: 0.75 })
  })
  it('treats a missing cost as 0 and cuts the list', () => {
    const rows = Array.from({ length: 20 }, (_, i) => row({ modelId: `m${i}`, tokensIn: i, costEur: undefined }))
    const groups = groupUsage(rows, (r) => r.modelId, () => undefined, 5)
    expect(groups).toHaveLength(5)
    expect(groups[0].cost).toBe(0)
  })
})

describe('formatEuro', () => {
  it('keeps small amounts readable', () => {
    expect(formatEuro(0, 'en')).toBe('€0.00')
    expect(formatEuro(12.5, 'en')).toBe('€12.50')
    expect(formatEuro(0.000025, 'en')).toBe('€0.00')
    expect(formatEuro(0.0123, 'en')).toBe('€0.012')
    expect(formatEuro(0.0004, 'en')).toBe('€0.0004')
  })
})

describe('parsePrice', () => {
  it('accepts numbers with comma or dot, empty as null, rejects the rest', () => {
    expect(parsePrice('3')).toBe(3)
    expect(parsePrice('3,5')).toBe(3.5)
    expect(parsePrice(' ')).toBeNull()
    expect(parsePrice('-1')).toBeUndefined()
    expect(parsePrice('abc')).toBeUndefined()
  })
})
