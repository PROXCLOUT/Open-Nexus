import { describe, expect, it } from 'vitest'
import { amountText, parseAmount, pricingBody, pricingDraft } from '@/components/store/storeAdmin'
import { priceBadge } from '@/utils/storePrice'

describe('price form', () => {
  it('parses amounts with comma or point into minor units', () => {
    expect(parseAmount('19,00')).toBe(1900)
    expect(parseAmount('19.5')).toBe(1950)
    expect(parseAmount('7')).toBe(700)
    expect(parseAmount('0')).toBeNull()
    expect(parseAmount('1,999')).toBeNull()
    expect(parseAmount('abc')).toBeNull()
    expect(amountText(1900)).toBe('19.00')
  })

  it('builds the API body only for a valid paid entry', () => {
    const d = pricingDraft({ type: 'paid', price: { amount: 1900, currency: 'eur', interval: 'yearly' }, freeFor: { everyone: false, planIds: ['p1'], customerIds: [], subscriptionIds: [] } })
    expect(pricingBody(d)).toEqual({ type: 'paid', price: { amount: 1900, currency: 'eur', interval: 'yearly' }, providerPriceId: null, freeFor: { everyone: false, planIds: ['p1'], customerIds: [], subscriptionIds: [] } })
    expect(pricingBody({ ...d, amount: '' })).toBeNull()
    expect(pricingBody({ ...d, currency: 'EURO' })).toBeNull()
    expect(pricingBody({ ...d, type: 'free' })).toEqual({ type: 'free' })
    expect(pricingDraft(undefined).type).toBe('free')
  })
})

describe('price badge', () => {
  const paid = { type: 'paid', amount: 1900, currency: 'eur', interval: 'monthly', free: false, freeReason: null } as const

  it('shows free entries and entries without pricing as free', () => {
    expect(priceBadge(undefined).key).toBe('store.price.free')
    expect(priceBadge({ type: 'free', free: true }).key).toBe('store.price.free')
  })

  it('shows the price of a paid entry with its period', () => {
    const b = priceBadge(paid)
    expect(b.key).toBe('store.price.monthly')
    expect(b.params.amount).toContain('19')
    expect(b.struck).toBeNull()
  })

  it('shows "free in your plan" with the normal price struck through', () => {
    const b = priceBadge({ ...paid, free: true, freeReason: 'plan' })
    expect(b.key).toBe('store.price.free_plan')
    expect(b.struck).toContain('19')
    expect(priceBadge({ ...paid, free: true, freeReason: 'customer' }).key).toBe('store.price.free_customer')
    expect(priceBadge({ ...paid, free: true, freeReason: 'operator' }).key).toBe('store.price.free_operator')
  })
})
