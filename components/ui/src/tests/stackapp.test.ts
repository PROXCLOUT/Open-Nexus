import { describe, expect, it } from 'vitest'
import { visibleSections } from '../navContext'
import { groupByStack, hiddenServiceSections, newerStackVersion, noWebsiteReason, offeredServiceSections, serviceTabs, stackAppRunsItself, stackMember } from '../views/services/serviceSections'

const can = (...have: string[]) => (...needed: string[]) => needed.some((n) => have.includes(n))
const OPERATOR = can('service.deploy', 'service.logs', 'service.env.read', 'php.read', 'files.read', 'terminal.use')
const tabs = (s: Parameters<typeof serviceTabs>[0], simple = false) => serviceTabs(s, { can: OPERATOR, simple })

const app = { kind: 'catalog', runtime: null, catalog: { catalogId: 'local.kiwi', version: '1.1.0' }, stack: { role: 'app', appServiceId: 'a', members: [{ id: 'w', role: 'website' }, { id: 'd', role: 'database' }] } }
const appNoDb = { ...app, stack: { ...app.stack, members: [{ id: 'w', role: 'website' }] } }
const member = { kind: 'website', runtime: { kind: 'php' }, stack: { role: 'website', appServiceId: 'a', members: [] } }
const oldTemplate = { kind: 'catalog', runtime: null, catalog: { catalogId: 'local.kiwi', version: '1.0.0' } }

describe('stack app: ONE application with the tabs of its members', () => {
  it('the app shows PHP and Datenbank next to Domains and Einstellungen, but no deployments of its own', () => {
    expect(tabs(app)).toEqual(['overview', 'logs', 'env', 'domains', 'php', 'database', 'settings'])
    expect(tabs(app, true)).toEqual(['overview', 'domains', 'php', 'database', 'settings'])
    expect(tabs(appNoDb)).toEqual(['overview', 'logs', 'env', 'domains', 'php', 'settings']) // the database was deleted: no empty tab
    expect(serviceTabs(app, { can: can(), simple: false })).not.toContain('php') // php.read still decides
  })

  it('the sidebar offers PHP and Datenbank for the app, Dateien and Terminal stay (they open the website)', () => {
    const ids = visibleSections('service', { can: OPERATOR, simple: false, offers: offeredServiceSections(app) }).map((s) => s.id)
    expect(ids).toEqual(expect.arrayContaining(['php', 'database', 'files', 'terminal']))
    expect(hiddenServiceSections(app)).toEqual(['deployments'])
    expect(offeredServiceSections(appNoDb)).toEqual(['php'])
    expect(stackMember(app, 'website')?.id).toBe('w')
    expect(stackMember(member, 'website')).toBeNull()
  })

  it('a member and a plain service keep their own tabs (no Datenbank tab, nothing from the app)', () => {
    expect(tabs(member)).toEqual(['overview', 'deployments', 'logs', 'env', 'domains', 'php', 'settings'])
    expect(offeredServiceSections(member)).toEqual(['php'])
    expect(offeredServiceSections({ kind: 'website', runtime: { kind: 'static' } })).toEqual([])
  })

  it('a template WITHOUT a stack (old 1.0.0) keeps the hint: no website, install the new version', () => {
    expect(noWebsiteReason(oldTemplate)).toBe('script')
    expect(noWebsiteReason(app)).toBeNull() // the website member has the document root
    expect(tabs(oldTemplate)).not.toContain('php')
    expect(offeredServiceSections(oldTemplate)).toEqual([])
    expect(newerStackVersion({ catalog: { version: '1.0.0' } }, { version: '1.1.0', stack: {} })).toBe(true)
  })
})

describe('stack app with its own program (Lodestone)', () => {
  it('shows its own log and address; KIWI keeps the website ones', () => {
    expect(stackAppRunsItself({ ...app, runtime: { kind: 'binary' }, catalog: { catalogId: 'local.lodestone' } })).toBe(true)
    expect(stackAppRunsItself(app)).toBe(false)
    expect(stackAppRunsItself({ kind: 'app', runtime: { kind: 'binary' } })).toBe(false) // not a stack app
  })
})

describe('services list: members sit under their app', () => {
  const row = (id: string, stack?: { role: string; appServiceId: string } | null) => ({ id, stack })
  it('moves website and database directly below the app and leaves everything else in place', () => {
    const items = [row('db-solo'), row('kiwi-db', { role: 'database', appServiceId: 'kiwi' }), row('kiwi', { role: 'app', appServiceId: 'kiwi' }), row('plain'), row('kiwi-web', { role: 'website', appServiceId: 'kiwi' })]
    expect(groupByStack(items).map((r) => r.id)).toEqual(['db-solo', 'kiwi', 'kiwi-db', 'kiwi-web', 'plain'])
  })
  it('a member whose app is not on the page stays where it is; a plain list is unchanged', () => {
    const items = [row('a'), row('m', { role: 'website', appServiceId: 'elsewhere' }), row('b')]
    expect(groupByStack(items)).toEqual(items)
  })
})
