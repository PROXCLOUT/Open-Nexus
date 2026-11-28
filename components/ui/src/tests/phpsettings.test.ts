import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { CONTEXTS, activeSection, visibleSections } from '../navContext'
import { hiddenServiceSections, isPhpWebsite, newerStackVersion, noWebsiteReason, offeredServiceSections, serviceTabs } from '../views/services/serviceSections'
import { PHP_GROUPS, defaultsBody, directiveBody, groupRows, parseExtraDirectives, type PhpDirective } from '../views/services/phpDirectives'

const can = (...have: string[]) => (...needed: string[]) => needed.some((n) => have.includes(n))
const OPERATOR = can('service.deploy', 'service.logs', 'service.env.read', 'php.read', 'files.read', 'terminal.use')

const phpSite = { kind: 'website', runtime: { kind: 'php' } }
const staticSite = { kind: 'website', runtime: { kind: 'static' } }
const database = { kind: 'database', runtime: null }
const script = { kind: 'catalog', runtime: null, catalog: { catalogId: 'local.kiwi', version: '1.0.0' } }

describe('service sections: derived from the loaded service, not from the route', () => {
  it('PHP only for a website that runs PHP', () => {
    expect(isPhpWebsite(phpSite)).toBe(true)
    expect(isPhpWebsite({ kind: 'website', runtime: { kind: 'php-legacy' } })).toBe(true)
    for (const s of [staticSite, database, script, { kind: 'app', runtime: { kind: 'php' } }, null, undefined]) expect(isPhpWebsite(s)).toBe(false)
  })

  it('the sidebar offers PHP only once the service is loaded and runs PHP', () => {
    const ids = (offers: readonly string[] | null | undefined) => visibleSections('service', { can: OPERATOR, simple: false, offers }).map((s) => s.id)
    expect(ids(undefined)).not.toContain('php') // while loading: never flaps in
    expect(ids(offeredServiceSections(staticSite))).not.toContain('php')
    expect(ids(offeredServiceSections(script))).not.toContain('php')
    expect(ids(offeredServiceSections(phpSite))).toContain('php')
    expect(CONTEXTS.service.sections.find((s) => s.id === 'php')?.optIn).toBe(true)
  })

  it('Dateien and the service page publish the same sections (one derivation, no flapping tab)', () => {
    const dir = join(__dirname, '..', 'views')
    for (const f of ['services/ServiceView.vue', 'files/FilesWorkspaceView.vue']) {
      const src = readFileSync(join(dir, f), 'utf8')
      expect(src, f).toContain('offeredServiceSections(')
      expect(src, f).toContain('hiddenServiceSections(')
    }
    expect(hiddenServiceSections(database)).toEqual(expect.arrayContaining(['deployments', 'domains', 'files']))
    expect(hiddenServiceSections(phpSite)).toEqual([])
  })

  it('tabs: PHP between Domains and Einstellungen for PHP websites only; a database has no deployments or domains', () => {
    const t = (s: Parameters<typeof serviceTabs>[0], simple = false) => serviceTabs(s, { can: OPERATOR, simple })
    expect(t(phpSite)).toEqual(['overview', 'deployments', 'logs', 'env', 'domains', 'php', 'settings'])
    expect(t(staticSite)).toEqual(['overview', 'deployments', 'logs', 'env', 'domains', 'settings'])
    expect(t(database)).toEqual(['overview', 'logs', 'settings'])
    expect(t(phpSite, true)).toEqual(['overview', 'domains', 'php', 'settings'])
    expect(t(undefined)).toEqual(['overview', 'logs', 'domains', 'settings']) // not loaded yet: no PHP, no deployments
    expect(serviceTabs(phpSite, { can: can(), simple: false })).not.toContain('php') // needs php.read
  })

  it('clicking PHP opens the PHP page: /services/:id/php reaches the service view, other sections fall back to the overview', () => {
    const src = readFileSync(join(__dirname, '..', 'router.ts'), 'utf8')
    expect(src).toContain("'services/:id/:section?'")
    // the files route only claims files|sftp|terminal, so `php` is not swallowed by it
    expect(src).toContain('services/:id/:section(${section})')
    expect(['files', 'sftp', 'terminal']).not.toContain('php')
    const allowed = serviceTabs(phpSite, { can: OPERATOR, simple: false })
    expect(activeSection({ params: { section: 'php' }, query: {} }, allowed)).toBe('php')
    expect(activeSection({ params: {}, query: { tab: 'php' } }, allowed)).toBe('php')
    // a service without PHP never renders a PHP page: the URL lands on the overview (and Einstellungen explains why)
    expect(activeSection({ params: { section: 'php' }, query: {} }, serviceTabs(staticSite, { can: OPERATOR, simple: false }))).toBe('overview')
  })
})

describe('no web server: why there is no document root and no PHP', () => {
  it('names the reason', () => {
    expect(noWebsiteReason(script)).toBe('script')
    expect(noWebsiteReason(database)).toBe('database')
    expect(noWebsiteReason({ kind: 'app', runtime: { kind: 'node' } })).toBe('app')
    expect(noWebsiteReason(phpSite)).toBeNull()
    expect(noWebsiteReason(null)).toBeNull()
  })

  it('hints at the new version with stack only for a script template and a newer store version that has one', () => {
    const stack = { website: {}, requires: [] }
    expect(newerStackVersion(script, { version: '1.1.0', stack })).toBe(true)
    expect(newerStackVersion(script, { version: '1.0.0', stack })).toBe(false)
    expect(newerStackVersion(script, { version: '2.0.0', stack: null })).toBe(false)
    expect(newerStackVersion({ catalog: { version: '1.0.0', stack: { websiteId: 'w' } } }, { version: '2.0.0', stack })).toBe(false) // already installed with stack
    expect(newerStackVersion(script, null)).toBe(false)
  })
})

const d = (id: string, type: PhpDirective['type'], value: PhpDirective['value'], extra: Partial<PhpDirective> = {}): PhpDirective => ({
  id, ini: id.replace('advanced.', ''), group: id.startsWith('advanced.') ? 'advanced' : 'basic', type, value, default: value, builtin: value, inherited: false, ...extra,
} as PhpDirective)

const rows = [
  d('memoryLimit', 'size', '256M', { ini: 'memory_limit' }),
  d('maxExecutionTime', 'int', 30, { ini: 'max_execution_time', min: 1, max: 600 }),
  d('displayErrors', 'bool', false, { ini: 'display_errors' }),
  d('opcache.enabled', 'bool', true, { ini: 'opcache.enable' }),
  d('errorReporting', 'enum', 'recommended', { ini: 'error_reporting', options: ['recommended', 'all', 'errors_only'] }),
  d('advanced.max_input_time', 'int', 60, { min: -1, max: 600 }),
  d('advanced.short_open_tag', 'bool', false),
]
const values = (r = rows) => Object.fromEntries(r.map((x) => [x.id, x.type === 'bool' ? !!x.value : String(x.value)]))

describe('PHP table: groups', () => {
  it('every directive is in exactly one group, Performance & Sicherheit and Allgemein', () => {
    const all = PHP_GROUPS.flatMap((g) => [...g.ids])
    expect(new Set(all).size).toBe(all.length)
    expect(all).toHaveLength(24) // the allowlist of nexusd (`php.config.set`)
    expect(PHP_GROUPS.map((g) => g.id)).toEqual(['performance', 'general'])
    expect(PHP_GROUPS[0].ids).toEqual(expect.arrayContaining(['memoryLimit', 'maxExecutionTime', 'postMaxSize', 'uploadMaxFilesize', 'advanced.max_input_time', 'opcache.enabled', 'opcacheMemoryConsumption']))
    expect(PHP_GROUPS[1].ids).toEqual(expect.arrayContaining(['displayErrors', 'advanced.log_errors', 'errorReporting', 'dateTimezone', 'advanced.short_open_tag']))
  })

  it('rows keep their group order and an unknown directive lands in "general" instead of vanishing', () => {
    const grouped = groupRows([...rows, d('futureKnob', 'int', 1)])
    expect(grouped[0].rows.map((r) => r.id)).toEqual(['memoryLimit', 'maxExecutionTime', 'advanced.max_input_time', 'opcache.enabled'])
    expect(grouped[1].rows.map((r) => r.id)).toEqual(['displayErrors', 'errorReporting', 'advanced.short_open_tag', 'futureKnob'])
  })
})

describe('PHP table: request body', () => {
  const loaded = { inherit: ['memoryLimit', 'displayErrors'] as string[], advanced: {} as Record<string, unknown> }

  it('nothing edited, nothing sent', () => {
    expect(directiveBody(rows, { values: values(), inherit: [...loaded.inherit] }, loaded)).toEqual({})
  })

  it('"Standard verwenden" on sends only the list (the plan shows what changes)', () => {
    const body = directiveBody(rows, { values: values(), inherit: [...loaded.inherit, 'maxExecutionTime'] }, loaded)
    expect(body).toEqual({ inherit: ['displayErrors', 'maxExecutionTime', 'memoryLimit'] })
  })

  it('leaving the default sends the value that was shown, an edited value is typed', () => {
    const state = { values: { ...values(), memoryLimit: '512M', maxExecutionTime: '90', 'advanced.max_input_time': '120' }, inherit: ['displayErrors'] }
    const body = directiveBody(rows, state, loaded)
    expect(body).toEqual({ memoryLimit: '512M', maxExecutionTime: 90, advanced: { max_input_time: 120 }, inherit: ['displayErrors'] })
  })

  it('leaving the default without editing still pins the shown value', () => {
    expect(directiveBody(rows, { values: values(), inherit: ['displayErrors'] }, loaded)).toEqual({ memoryLimit: '256M', inherit: ['displayErrors'] })
  })

  it('opcache switches go into the opcache object; an inherited advanced key leaves the map', () => {
    const l = { inherit: [] as string[], advanced: { max_input_time: 90 } as Record<string, unknown> }
    expect(directiveBody(rows, { values: { ...values(), 'opcache.enabled': false }, inherit: [] }, l)).toEqual({ opcache: { enabled: false } })
    expect(directiveBody(rows, { values: values(), inherit: ['advanced.max_input_time'] }, l)).toEqual({ advanced: {}, inherit: ['advanced.max_input_time'] })
  })

  it('system defaults: only values that differ from the PHP value, typed', () => {
    const f = { ...values(), memoryLimit: '512M', maxExecutionTime: '30', displayErrors: true, 'advanced.max_input_time': '120' }
    expect(defaultsBody(rows, f)).toEqual({ memoryLimit: '512M', displayErrors: true, 'advanced.max_input_time': 120 })
    expect(defaultsBody(rows, values())).toEqual({})
  })
})

describe('Zusätzliche Direktiven', () => {
  it('accepts allowlisted keys, typed like the table', () => {
    const r = parseExtraDirectives('; comment\nmemory_limit = 512M\ndisplay_errors = On\nmax_execution_time=90\nerror_reporting = all\nshort_open_tag = "0"\n', rows)
    expect(r.problems).toEqual([])
    expect(r.entries).toEqual([
      { id: 'memoryLimit', value: '512M' }, { id: 'displayErrors', value: true }, { id: 'maxExecutionTime', value: '90' },
      { id: 'errorReporting', value: 'all' }, { id: 'advanced.short_open_tag', value: false },
    ])
  })

  it('refuses everything else per line, nothing of it is sent', () => {
    const r = parseExtraDirectives('open_basedir = /\nauto_prepend_file = /tmp/x.php\nextension = evil.so\nnonsense\nmax_execution_time = soon\nerror_reporting = E_ALL\ndisplay_errors = maybe', rows)
    expect(r.entries).toEqual([])
    expect(r.problems.map((p) => [p.line, p.reason])).toEqual([[1, 'unknown'], [2, 'unknown'], [3, 'unknown'], [4, 'format'], [5, 'value'], [6, 'value'], [7, 'value']])
  })
})
