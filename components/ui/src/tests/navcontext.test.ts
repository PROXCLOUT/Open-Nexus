import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { MAIN_LIMIT, NAV, navLayout } from '../nav'
import { CONTEXTS, activeSection, backTarget, contextOfRoute, sectionPath, visibleSections, type ContextType } from '../navContext'

const READ = ['subscription.read', 'project.read', 'service.read', 'domain.read', 'backup.read', 'automation.read', 'help.read', 'mail.read']
const operator = [...READ, 'customer.create', 'serviceplan.manage', 'node.manage', 'system.read', 'system.update', 'extension.read', 'store.manage', 'software.read', 'billing.read', 'settings.read', 'php.system.read', 'ai.use', 'ai.manage', 'service.logs', 'service.env.read', 'service.deploy', 'automation.manage', 'backuptarget.read', 'metrics.system.read', 'stack.read']
const customer = [...READ, 'extension.read', 'software.read', 'billing.read', 'ai.use']
const can = (caps: string[]) => (...needed: string[]) => needed.some((n) => n === 'authenticated' || caps.includes(n))

describe('global sidebar level', () => {
  it('shows at most MAIN_LIMIT always-visible entries per role, the rest under "Mehr"', () => {
    for (const caps of [operator, customer, READ, []]) {
      const l = navLayout(caps)
      expect(l.main.length).toBeLessThanOrEqual(MAIN_LIMIT)
      expect(l.main.length + l.more.flatMap((g) => g.items).length + l.footer.length).toBe(navLayout(caps).main.length + navLayout(caps).more.flatMap((g) => g.items).length + navLayout(caps).footer.length)
    }
    expect(navLayout(customer).main.map((i) => i.id)).toEqual(['overview', 'subscriptions', 'projects', 'services', 'domains', 'backups'])
    expect(navLayout(operator).main.map((i) => i.id)).toEqual(['overview', 'customers', 'subscriptions', 'projects', 'services', 'domains', 'backups'])
  })

  it('docs are offered to operators and developers, not in the simple view, help stays in the footer', () => {
    expect(navLayout(operator).footer.map((i) => i.id)).toEqual(['help', 'docs'])
    expect(navLayout(operator, true).footer.map((i) => i.id)).toEqual(['help'])
    expect(navLayout(customer).footer.map((i) => i.id)).toEqual(['help'])
    expect(NAV.find((n) => n.id === 'docs')?.to).toBe('/docs')
  })

  it('every visible entry lands in exactly one tier', () => {
    const l = navLayout([...operator, 'files.read'])
    const all = [...l.main, ...l.more.flatMap((g) => g.items), ...l.footer].map((i) => i.id)
    expect(new Set(all).size).toBe(all.length)
    expect(all.sort()).toEqual(NAV.map((n) => n.id).sort())
  })
})

describe('contextual sidebar (derived from the route)', () => {
  // The router module creates a browser history on import, so the route table is checked from its source.
  const src = readFileSync(join(__dirname, '..', 'router.ts'), 'utf8')

  it('object routes carry a context and an optional :section', () => {
    const found = [...src.matchAll(/detailOf\([^)]*?, '(customer|subscription|project|environment|service)'\), '([a-z]+\/:id\/:section\?)'/g)].map((m) => m[1])
    expect(found.sort()).toEqual(['customer', 'environment', 'project', 'service', 'subscription'])
  })

  it('contextOfRoute needs meta.context and an id', () => {
    expect(contextOfRoute({ meta: { context: 'project' }, params: { id: 'p1' } })).toEqual({ type: 'project', id: 'p1' })
    expect(contextOfRoute({ meta: {}, params: { id: 'p1' } })).toBeNull()
    expect(contextOfRoute({ meta: { context: 'project' }, params: {} })).toBeNull()
  })

  it('active section: explicit ?tab= wins, then the path section, unknown falls back to the first', () => {
    const allowed = ['overview', 'services', 'domains']
    expect(activeSection({ params: { section: 'domains' }, query: {} }, allowed)).toBe('domains')
    expect(activeSection({ params: { section: 'domains' }, query: { tab: 'services' } }, allowed)).toBe('services')
    expect(activeSection({ params: { section: 'nope' }, query: {} }, allowed)).toBe('overview')
    expect(activeSection({ params: {}, query: {} }, allowed)).toBe('overview')
  })

  it('section paths: the first section is the object itself', () => {
    expect(sectionPath('project', 'p1', 'overview')).toBe('/projects/p1')
    expect(sectionPath('project', 'p1', 'services')).toBe('/projects/p1/services')
    expect(sectionPath('service', 's1', 'logs')).toBe('/services/s1/logs')
  })

  it('sections follow capabilities and the simple view', () => {
    const ids = (t: ContextType, caps: string[], simple: boolean) => visibleSections(t, { can: can(caps), simple }).map((s) => s.id)
    expect(ids('project', operator, false)).toEqual(['overview', 'environments', 'services', 'domains', 'backups', 'extensions', 'egress'])
    expect(ids('project', customer, true)).toEqual(['overview', 'environments', 'services', 'domains', 'backups', 'extensions'])
    expect(ids('service', operator, false)).toEqual(['overview', 'deployments', 'logs', 'env', 'domains', 'settings'])
    expect(ids('service', customer, true)).toEqual(['overview', 'domains', 'settings'])
    for (const t of Object.keys(CONTEXTS) as ContextType[]) expect(CONTEXTS[t].sections[0].id).toBe('overview')
  })

  it('"Zurück" leads one level up: Service → Projekt → Abonnement → Kunde → Kunden', () => {
    expect(backTarget('service', { type: 'project', id: 'p1', name: 'Shop' }, operator)).toEqual({ to: '/projects/p1', kind: 'nav.ctx.kind.project', name: 'Shop' })
    expect(backTarget('environment', { type: 'project', id: 'p1', name: 'Shop' }, customer).to).toBe('/projects/p1')
    expect(backTarget('project', { type: 'subscription', id: 's1', name: 'Hosting' }, customer).to).toBe('/subscriptions/s1')
    expect(backTarget('subscription', { type: 'customer', id: 'c1', name: 'Müller' }, operator).to).toBe('/customers/c1')
    expect(backTarget('customer', undefined, operator)).toEqual({ to: '/customers', list: 'nav.customers' })
  })

  it('falls back to the list when the parent is unknown or not reachable for the role', () => {
    expect(backTarget('service', undefined, operator)).toEqual({ to: '/services', list: 'nav.services' })
    expect(backTarget('subscription', { type: 'customer', id: 'c1', name: 'Müller' }, customer)).toEqual({ to: '/subscriptions', list: 'nav.subscriptions' })
  })
})
