import { describe, expect, it } from 'vitest'
import { demoModeAllowed } from '../utils/demoMode'

describe('demo mode guard (no invented data against a real nexusd)', () => {
  it('is off in production builds, even with the flag', () => {
    expect(demoModeAllowed({ DEV: false, VITE_NEXUS_DEMO: '1' })).toBe(false)
  })
  it('is off in a dev server without the fake-nexusd flag (real nexusd)', () => {
    expect(demoModeAllowed({ DEV: true })).toBe(false)
    expect(demoModeAllowed({ DEV: true, VITE_NEXUS_DEMO: '0' })).toBe(false)
  })
  it('is on only in dev on the fake nexusd (scripts/dev.sh sets VITE_NEXUS_DEMO=1)', () => {
    expect(demoModeAllowed({ DEV: true, VITE_NEXUS_DEMO: '1' })).toBe(true)
  })
  it('defaults to the real environment of the test run: no flag, no demo', () => {
    expect(demoModeAllowed()).toBe(false)
  })
})
