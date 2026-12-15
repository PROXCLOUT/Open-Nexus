import { describe, expect, it } from 'vitest'
import { NAV, groupedNav, hasAnyCapability, navLayout, visibleNav } from '../nav'
import { resolveGoto } from '../composables/useShortcuts'
import { effectiveCapabilities, simpleByDefault } from '../utils/caps'
import { usePrefs } from '../composables/usePrefs'
import type { Me } from '../api/types'

// Capability sets as granted by docs/architecture/control-plane.md (ADR-0007 table).
const READ = ['subscription.read', 'project.read', 'service.read', 'domain.read', 'backup.read', 'automation.read', 'help.read', 'help.create', 'mail.read']
const operator = [...READ, 'files.read', 'customer.create', 'customer.read', 'customer.suspend', 'serviceplan.manage', 'serviceplan.read', 'node.manage', 'system.read', 'system.update', 'extension.read', 'store.read', 'store.manage', 'software.read', 'billing.read', 'settings.read', 'security.read', 'ai.use', 'ai.manage', 'ai.assign', 'service.env.read', 'service.logs', 'automation.manage', 'automation.platform', 'php.system.read', 'backuptarget.read', 'metrics.system.read', 'stack.read']
const owner = [...READ, 'extension.read', 'software.read', 'billing.read', 'customer.read', 'customer.update', 'serviceplan.read', 'service.logs', 'service.env.read', 'service.manage', 'automation.manage', 'ai.use', 'ai.keys.manage']
const developer = [...READ, 'extension.read', 'software.read', 'service.logs', 'service.env.read', 'service.manage', 'automation.manage', 'ai.use', 'ai.keys.manage']
const editor = [...READ, 'service.logs', 'ai.use']
const readonly = [...READ]

const ids = (caps: string[]) => visibleNav(caps).map((i) => i.id)

describe('navigation by capability (ADR-0007)', () => {
  it('operator sees every area', () => {
    expect(ids(operator)).toEqual(NAV.map((n) => n.id))
  })

  it('customer owner sees the hosting areas but no operator areas', () => {
    expect(ids(owner)).toEqual(['overview', 'subscriptions', 'projects', 'services', 'domains', 'backups', 'mail', 'store', 'software', 'automations', 'ai', 'billing', 'security', 'help', 'docs'])
  })

  it('developer matches the customer table row', () => {
    expect(ids(developer)).toEqual(ids(owner).filter((id) => id !== 'billing'))
  })

  it('read-only members get no AI area', () => {
    expect(ids(readonly)).toEqual(['overview', 'subscriptions', 'projects', 'services', 'domains', 'backups', 'mail', 'automations', 'security', 'help'])
  })

  it('editor sees AI (assistant only) but not customers, plans, servers, updates or audit', () => {
    const v = ids(editor)
    expect(v).toContain('ai')
    for (const hidden of ['customers', 'plans', 'servers', 'updates', 'audit']) expect(v).not.toContain(hidden)
  })

  it('shows only overview and the own account security without any capability', () => {
    expect(ids([])).toEqual(['overview', 'security'])
  })

  it('areas are decided by capability, not by role names', () => {
    expect(ids(['customer.create'])).toContain('customers')
    expect(ids(['node.manage'])).toContain('servers')
    expect(ids(['system.read'])).toContain('audit')
    expect(ids(['system.read'])).not.toContain('updates')
  })

  it('groups follow Hosting / Automatisierung & KI / Betrieb / Verwaltung (operators) / System (everyone else) and drop empty groups', () => {
    expect(groupedNav(operator).map((g) => g.id)).toEqual(['hosting', 'automation', 'operations', 'admin', 'system'])
    expect(groupedNav(readonly).map((g) => g.id)).toEqual(['hosting', 'automation', 'system'])
    expect(groupedNav([]).map((g) => g.id)).toEqual(['hosting', 'system'])
  })

  it('splits the operator area: Betrieb (what runs) and Verwaltung (what is configured), apart from the customer areas', () => {
    const g = Object.fromEntries(groupedNav(operator).map((x) => [x.id, x.items.map((i) => i.id)]))
    expect(g.operations).toEqual(['world', 'servers', 'monitoring', 'stacks', 'php', 'backuptargets', 'updates', 'audit'])
    expect(g.admin).toEqual(['plans', 'billing', 'storeadmin', 'settings', 'security'])
    expect(groupedNav(operator).filter((x) => x.operator).map((x) => x.id)).toEqual(['operations', 'admin'])
    // customers keep their own account security under "System", never the operator groups
    const own = groupedNav(owner)
    expect(own.map((x) => x.id)).not.toContain('operations')
    expect(own.find((x) => x.id === 'system')?.items.map((i) => i.id)).toContain('security')
    expect(navLayout(operator).more.map((x) => x.id)).toEqual(['hosting', 'automation', 'operations', 'admin'])
  })

  it('single-owner mode (Einzelbetrieb) hides customers, subscriptions, plans and billing but nothing else', () => {
    const on = visibleNav(operator, { singleOwner: true }).map((i) => i.id)
    for (const hidden of ['customers', 'subscriptions', 'plans', 'billing']) expect(on).not.toContain(hidden)
    expect(on).toEqual(ids(operator).filter((id) => !['customers', 'subscriptions', 'plans', 'billing'].includes(id)))
    expect(on).toEqual(expect.arrayContaining(['projects', 'services', 'storeadmin', 'settings', 'security', 'world', 'updates']))
    expect(groupedNav(operator, { singleOwner: true }).find((x) => x.id === 'admin')?.items.map((i) => i.id)).toEqual(['storeadmin', 'settings', 'security'])
    expect(navLayout(operator, false, { singleOwner: true }).main.map((i) => i.id)).toEqual(['overview', 'projects', 'services', 'domains', 'backups'])
  })

  it('single-owner mode off: everything is back', () => {
    expect(visibleNav(operator, { singleOwner: false }).map((i) => i.id)).toEqual(NAV.map((n) => n.id))
    expect(visibleNav(operator, {}).map((i) => i.id)).toEqual(ids(operator))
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

describe('navigation from the union of me.capabilities and membership capabilities', () => {
  const member = (role: Me['memberships'][number]['role'], scope: 'customer' | 'subscription', capabilities: string[]) => ({ scope, id: 'x', name: 'x', role, capabilities })
  const me = (capabilities: string[], memberships: Me['memberships']): Me => ({ id: 'u', email: 'a@b.c', name: 'A', locale: 'de', capabilities, memberships })

  it('a customer owner with no platform capabilities can navigate through membership capabilities', () => {
    const owner_ = me([], [member('owner', 'customer', ['subscription.read', 'service.read', 'domain.read', 'project.read'])])
    expect(effectiveCapabilities(owner_)).toEqual(['subscription.read', 'service.read', 'domain.read', 'project.read'])
    expect(ids(effectiveCapabilities(owner_))).toEqual(['overview', 'subscriptions', 'projects', 'services', 'domains', 'security'])
  })

  it('merges platform and several memberships without duplicates', () => {
    const m = me(['system.read'], [member('developer', 'subscription', ['service.read', 'backup.read']), member('editor', 'subscription', ['service.read'])])
    expect(effectiveCapabilities(m).sort()).toEqual(['backup.read', 'service.read', 'system.read'])
    expect(effectiveCapabilities(null)).toEqual([])
  })

  it('"Einfache Ansicht" defaults on only for owner/admin/editor/readonly memberships', () => {
    expect(simpleByDefault(me([], [member('owner', 'customer', [])]))).toBe(true)
    expect(simpleByDefault(me([], [member('admin', 'customer', []), member('readonly', 'subscription', [])]))).toBe(true)
    expect(simpleByDefault(me([], [member('owner', 'customer', []), member('developer', 'subscription', [])]))).toBe(false)
    expect(simpleByDefault(me([], [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: [] }]))).toBe(false)
    expect(simpleByDefault(me([], []))).toBe(false)
  })

  it('a stored preference wins over the role default', () => {
    const { simpleMode, simplePref, simpleDefault } = usePrefs()
    simplePref.value = null
    simpleDefault.value = true
    expect(simpleMode.value).toBe(true)
    simpleMode.value = false
    expect(simpleMode.value).toBe(false)
    simplePref.value = null
    simpleDefault.value = false
  })
})
