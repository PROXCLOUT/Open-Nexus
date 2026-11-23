import { describe, expect, it } from 'vitest'
import { NAV, groupedNav, hasAnyCapability, visibleNav } from '../nav'
import { resolveGoto } from '../composables/useShortcuts'

// Capability sets as granted by docs/architecture/control-plane.md (ADR-0007 table).
const READ = ['subscription.read', 'service.read', 'domain.read', 'backup.read', 'automation.read', 'help.read', 'help.create']
const operator = [...READ, 'customer.create', 'customer.read', 'customer.suspend', 'serviceplan.manage', 'serviceplan.read', 'node.manage', 'system.read', 'system.update', 'ai.use', 'ai.manage', 'ai.assign', 'service.env.read', 'service.logs', 'automation.manage', 'automation.platform']
const owner = [...READ, 'customer.read', 'customer.update', 'serviceplan.read', 'service.logs', 'service.env.read', 'service.manage', 'automation.manage', 'ai.use', 'ai.keys.manage']
const developer = [...READ, 'service.logs', 'service.env.read', 'service.manage', 'automation.manage', 'ai.use', 'ai.keys.manage']
const editor = [...READ, 'service.logs', 'ai.use']
const readonly = [...READ]

const ids = (caps: string[]) => visibleNav(caps).map((i) => i.id)

describe('navigation by capability (ADR-0007)', () => {
  it('operator sees every area', () => {
    // 'security' is a reserved slot: hidden until the capability `security.read` exists
    expect(ids(operator)).toEqual(NAV.map((n) => n.id).filter((id) => id !== 'security'))
    expect(ids([...operator, 'security.read'])).toContain('security')
  })

  it('customer owner sees the hosting areas but no operator areas', () => {
    expect(ids(owner)).toEqual(['overview', 'subscriptions', 'services', 'domains', 'backups', 'automations', 'ai', 'help'])
  })

  it('developer matches the customer table row', () => {
    expect(ids(developer)).toEqual(ids(owner))
  })

  it('read-only members get no AI area', () => {
    expect(ids(readonly)).toEqual(['overview', 'subscriptions', 'services', 'domains', 'backups', 'automations', 'help'])
  })

  it('editor sees AI (assistant only) but not customers, plans, servers, updates or audit', () => {
    const v = ids(editor)
    expect(v).toContain('ai')
    for (const hidden of ['customers', 'plans', 'servers', 'updates', 'audit']) expect(v).not.toContain(hidden)
  })

  it('shows only the overview without any capability', () => {
    expect(ids([])).toEqual(['overview'])
  })

  it('areas are decided by capability, not by role names', () => {
    expect(ids(['customer.create'])).toContain('customers')
    expect(ids(['node.manage'])).toContain('servers')
    expect(ids(['system.read'])).toContain('audit')
    expect(ids(['system.read'])).not.toContain('updates')
  })

  it('groups follow Hosting / Automatisierung & KI / System and drop empty groups', () => {
    expect(groupedNav(operator).map((g) => g.id)).toEqual(['hosting', 'automation', 'system'])
    expect(groupedNav(readonly).map((g) => g.id)).toEqual(['hosting', 'automation', 'system'])
    expect(groupedNav([]).map((g) => g.id)).toEqual(['hosting'])
  })

  it('hasAnyCapability treats authenticated as always granted', () => {
    expect(hasAnyCapability([], ['authenticated'])).toBe(true)
    expect(hasAnyCapability(['x'], ['y', 'z'])).toBe(false)
    expect(hasAnyCapability(['z'], ['y', 'z'])).toBe(true)
  })

  it('shortcuts are unique letters and never reach hidden areas', () => {
    const letters = NAV.map((n) => n.shortcut)
    expect(new Set(letters).size).toBe(letters.length)
    const allowed = new Set(ids(owner))
    expect(resolveGoto('s', allowed)).toBe('/services')
    expect(resolveGoto('c', allowed)).toBeUndefined() // g c = Kunden is operator only
    expect(resolveGoto('C', new Set(ids(operator)))).toBe('/customers')
  })
})
