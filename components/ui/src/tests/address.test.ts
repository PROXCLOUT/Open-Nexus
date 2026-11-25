import { describe, expect, it } from 'vitest'
import { pickPrimary, safeHref, serviceAddress, temporaryButton } from '../utils/address'

describe('Adresse eines Services', () => {
  it('eigene Domain vor temporärer Adresse vor Plattform-Adresse', () => {
    const platform = { hostname: 'web.alpha.nexus.localhost', kind: 'platform' as const }
    const temp = { hostname: 'blue-fox-4f2a.pipercode.dev', kind: 'temporary' as const }
    const own = { hostname: 'shop.kunde.de', kind: 'custom' as const, verification: { status: 'verified' } }
    expect(pickPrimary([platform, temp, own])).toBe(own)
    expect(pickPrimary([platform, temp])).toBe(temp)
    expect(pickPrimary([platform])).toBe(platform)
    expect(pickPrimary([])).toBeUndefined()
  })

  it('eine noch nicht bestätigte eigene Domain verdrängt die temporäre Adresse nicht', () => {
    const temp = { hostname: 'a-b-0000.pipercode.dev', kind: 'temporary' as const }
    const pending = { hostname: 'neu.kunde.de', kind: 'custom' as const, verification: { status: 'pending' } }
    expect(pickPrimary([pending, temp])).toBe(temp)
  })

  it('zeigt die interne Plattform-Adresse nur Betreibern', () => {
    const s = { url: 'https://blue-fox-4f2a.pipercode.dev', urlKind: 'temporary' as const, internalUrl: 'https://web.alpha.nexus.localhost' }
    expect(serviceAddress(s, true).internal).toBe('https://web.alpha.nexus.localhost')
    expect(serviceAddress(s, false).internal).toBeUndefined()
    expect(serviceAddress(s, false).kind).toBe('temporary')
    expect(safeHref('javascript:alert(1)')).toBeUndefined()
  })

  it('Button „Temporäre Domain“: nur für Webservices und mit Domain-Recht, auffällig ohne bessere Adresse', () => {
    expect(temporaryButton({ kind: 'website', urlKind: 'platform' }, true)).toEqual({ visible: true, prominent: true })
    expect(temporaryButton({ kind: 'app', urlKind: 'temporary' }, true)).toEqual({ visible: true, prominent: false })
    expect(temporaryButton({ kind: 'database' }, true).visible).toBe(false)
    expect(temporaryButton({ kind: 'website' }, false).visible).toBe(false)
  })
})
