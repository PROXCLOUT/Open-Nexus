import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { evaluateReturn, useBillingReturn, type CustomerBilling } from '../composables/useBillingReturn'
import { safeHttps } from '../utils/money'

const billing = (over: Partial<CustomerBilling> & { status?: 'active' | 'past_due' | 'none'; verified?: boolean } = {}): CustomerBilling => ({
  customerId: 'c1', providerLinked: true,
  subscriptions: [{ subscriptionId: 's1', subscriptionName: 'Shop', status: over.status ?? 'none', lastVerifiedAt: null, lastVerifiedBy: over.verified ? 'webhook' : null }],
  pendingCheckout: over.pendingCheckout,
})

describe('billing return page never trusts the redirect', () => {
  beforeEach(() => { vi.useFakeTimers() })
  afterEach(() => { vi.useRealTimers() })

  it('stays "checking" while the verified status has not changed, whatever the URL says', async () => {
    // Even if the browser came back with ?success=1&session_id=cs_test_x the composable only sees polled data.
    const load = vi.fn(async () => billing({ pendingCheckout: { checkoutId: 'k', planId: 'p', status: 'awaiting_confirmation', expiresAt: '2026-01-01T00:00:00Z' } }))
    const refresh = vi.fn(async () => billing({ pendingCheckout: { checkoutId: 'k', planId: 'p', status: 'awaiting_confirmation', expiresAt: '2026-01-01T00:00:00Z' } }))
    const r = useBillingReturn({ load, refresh, intervalMs: 1000, slowAfter: 3 })
    r.start()
    await vi.advanceTimersByTimeAsync(0)
    expect(r.state.value).toBe('checking')
    await vi.advanceTimersByTimeAsync(2000)
    expect(r.polls.value).toBeGreaterThanOrEqual(3)
    expect(r.state.value).toBe('slow') // still no confirmation: only says it takes longer, never "paid"
    r.stop()
  })

  it('confirms only when the polled status is active and verified by webhook or reconciliation', async () => {
    let calls = 0
    const next = async () => (++calls < 3 ? billing({ status: 'none' }) : billing({ status: 'active', verified: true }))
    const r = useBillingReturn({ load: next, refresh: next, intervalMs: 500 })
    r.start()
    await vi.advanceTimersByTimeAsync(0)
    expect(r.state.value).toBe('checking')
    await vi.advanceTimersByTimeAsync(1500)
    expect(r.state.value).toBe('confirmed')
    r.stop()
  })

  it('actively asks the provider (refresh) in addition to reading', async () => {
    const load = vi.fn(async () => billing())
    const refresh = vi.fn(async () => billing())
    const r = useBillingReturn({ load, refresh, intervalMs: 100 })
    r.start()
    await vi.advanceTimersByTimeAsync(350)
    expect(refresh).toHaveBeenCalled()
    expect(load).toHaveBeenCalled()
    r.stop()
  })

  it('an active but unverified subscription is not enough', () => {
    expect(evaluateReturn(billing({ status: 'active', verified: false }))).toBe('checking')
    expect(evaluateReturn(billing({ status: 'active', verified: true }))).toBe('confirmed')
    expect(evaluateReturn(billing({ status: 'active', verified: true, pendingCheckout: { checkoutId: 'k', planId: 'p', status: 'open', expiresAt: 'x' } }))).toBe('checking')
    expect(evaluateReturn(billing({ pendingCheckout: { checkoutId: 'k', planId: 'p', status: 'expired', expiresAt: 'x' } }))).toBe('expired')
  })

  it('the page and its composable do not read redirect parameters', () => {
    const root = join(__dirname, '..')
    const sources = [readFileSync(join(root, 'views/billing/BillingReturn.vue'), 'utf8'), readFileSync(join(root, 'composables/useBillingReturn.ts'), 'utf8')].join('\n')
    const code = sources.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '')
    expect(code).not.toMatch(/session_id|success|\.query\.(status|success|payment)/)
    expect(code).not.toMatch(/location\.search|URLSearchParams/)
  })
})

describe('hosted pages', () => {
  it('only https addresses are followed', () => {
    expect(safeHttps('https://checkout.stripe.com/c/pay/cs_test')).toBe('https://checkout.stripe.com/c/pay/cs_test')
    expect(safeHttps('http://checkout.stripe.com/x')).toBeUndefined()
    expect(safeHttps('javascript:alert(1)')).toBeUndefined()
    expect(safeHttps(null)).toBeUndefined()
  })
})
