import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { billingRows, isLate, lateSubscriptions, type BillingRow } from '../utils/billingRows'

const row = (over: Partial<BillingRow>): BillingRow => ({
  customerId: 'c', customerName: 'Acme', subscriptionId: 's', subscriptionName: 'Shop', status: 'active', suspendedForNonpayment: false, ...over,
})

describe('operator billing views', () => {
  const rows = [
    row({ subscriptionId: '1', customerName: 'Zeta', status: 'active' }),
    row({ subscriptionId: '2', customerName: 'Beta', status: 'past_due', graceEndsAt: '2026-12-20T00:00:00Z' }),
    row({ subscriptionId: '3', customerName: 'Alpha', status: 'unpaid', graceEndsAt: '2026-12-10T00:00:00Z', suspendedForNonpayment: true }),
    row({ subscriptionId: '4', customerName: 'Gamma', status: 'trial' }),
  ]

  it('knows which states are failed payments', () => {
    expect(rows.map((r) => isLate(r))).toEqual([false, true, true, false])
  })

  it('lists failed payments most urgent first (grace period ends soonest)', () => {
    expect(lateSubscriptions(rows).map((r) => r.subscriptionId)).toEqual(['3', '2'])
  })

  it('shows every subscription unless only failed payments are asked for', () => {
    expect(billingRows(rows, false)).toHaveLength(4)
    expect(billingRows(rows, true).map((r) => r.subscriptionId)).toEqual(['3', '2'])
  })
})

describe('billing i18n of the connector views', () => {
  const dir = join(__dirname, '..', 'i18n', 'parts')
  const load = (l: string) => JSON.parse(readFileSync(join(dir, `billingops.${l}.json`), 'utf8')) as Record<string, string>

  it('has the same keys in all four languages and no placeholders lost', () => {
    const de = load('de')
    for (const l of ['en', 'fr', 'es']) {
      const other = load(l)
      expect(Object.keys(other).sort()).toEqual(Object.keys(de).sort())
      for (const [k, v] of Object.entries(de)) {
        const vars = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort()
        expect(vars(other[k]), `${l} ${k}`).toEqual(vars(v))
      }
    }
  })

  it('explains every field of the price form (hint, help, example)', () => {
    const de = load('de')
    for (const k of ['amount_hint', 'amount_help', 'amount_example']) expect(de[`billing.prices.${k}`]).toBeTruthy()
  })
})
