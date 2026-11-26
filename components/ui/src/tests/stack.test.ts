import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import StackTab from '../views/store-admin/StackTab.vue'
import InputsBuilder from '../components/store/InputsBuilder.vue'
import { clone, DB_FORMATS, draftFrom, emptyStack, patchBody, stackBody, stackDraft, stackProblems, type Detail, type VersionView } from '../components/store/storeAdmin'
import { databaseFits, versionAtLeast } from '../utils/stack'
import type { S } from '../api/types'

async function render(component: Component, props: Record<string, unknown> = {}) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

const stack: S['StoreItemStack'] = {
  website: { documentRoot: 'public', php: { version: '8.4', extensions: ['imagick', 'intl'] }, urlAs: 'APP_URL' },
  requires: [{ kind: 'database', engine: 'mariadb', minVersion: '10.11', version: '11.8', as: 'DATABASE_URL', format: DB_FORMATS.mariadb }],
}

const detail = (head: Partial<VersionView> = {}): Detail => ({
  id: 'local.kiwi', kind: 'template', name: 'KIWI', description: null, icon: null, category: 'cms', trust: 'local', status: 'draft', visibility: { mode: 'operators', planIds: [] },
  headVersion: '1.0.0', publishedVersion: null, versions: 1, installations: 0, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z',
  head: {
    version: '1.0.0', digest: 'sha256:abc', sealed: false, createdAt: '2026-01-01T00:00:00Z', installations: 0, hasScripts: true, permissions: [], egress: [],
    source: { type: 'script' }, inputs: [], resources: { memoryMB: 0, diskGB: 0, cpu: 0 }, scripts: { install: 'echo a\n', update: null, uninstall: null, healthcheck: null },
    scriptSha256: {}, timeoutSeconds: 1800, runAs: 'project', stack: null, ...head,
  },
} as Detail)

beforeAll(() => setLocale('de'))

describe('stack of a template (editor model)', () => {
  it('no stack is an empty, disabled draft and no change', () => {
    const base = draftFrom(detail())
    expect(base.stack.enabled).toBe(false)
    expect(patchBody(clone(base), base)).toEqual({})
    expect(stackBody(base.stack)).toBeNull()
  })

  it('a stack survives the round trip draft to API shape and back', () => {
    const d = stackDraft(stack)
    expect(d).toMatchObject({ enabled: true, website: true, documentRoot: 'public', phpVersion: '8.4', extensions: ['imagick', 'intl'], urlAs: 'APP_URL', database: true, engine: 'mariadb', minVersion: '10.11', version: '11.8', as: 'DATABASE_URL' })
    expect(stackBody(d)).toEqual(stack)
  })

  it('Node.js for the build scripts is part of the stack and survives the round trip', () => {
    const withNode = { ...stack, website: { ...stack.website!, node: '22' as const } }
    const d = stackDraft(withNode)
    expect(d.node).toBe('22')
    expect(stackBody(d)).toEqual(withNode)
    expect(stackBody({ ...d, node: '' })?.website).not.toHaveProperty('node')
  })

  it('the patch holds the stack only when it changed, and null removes it', () => {
    const base = draftFrom(detail({ stack }))
    const draft = clone(base)
    expect(patchBody(draft, base)).toEqual({})
    draft.stack.extensions.push('zip')
    expect((patchBody(draft, base).stack as S['StoreItemStack']).website?.php?.extensions).toEqual(['imagick', 'intl', 'zip'])
    draft.stack.enabled = false
    expect(patchBody(draft, base)).toEqual({ stack: null })
  })

  it('a stack without website keeps the database, empty optional texts become null', () => {
    const d = { ...emptyStack(), enabled: true, website: false }
    expect(stackBody(d)).toEqual({ website: null, requires: [{ kind: 'database', engine: 'mariadb', minVersion: null, version: null, as: 'DATABASE_URL', format: DB_FORMATS.mariadb }] })
  })

  it('finds what the server would refuse: variable that is an input, bad format, bad root, nothing to create', () => {
    const d = { ...stackDraft(stack) }
    expect(stackProblems(d, [])).toEqual([])
    expect(stackProblems(d, ['DATABASE_URL'])).toContain('as_is_input')
    expect(stackProblems({ ...d, format: 'mysql://{user}@{host}/{db}' }, [])).toContain('format')
    expect(stackProblems({ ...d, format: '{password}{nope}' }, [])).toContain('format')
    expect(stackProblems({ ...d, documentRoot: '../etc' }, [])).toContain('document_root')
    expect(stackProblems({ ...d, minVersion: 'ten' }, [])).toContain('version')
    expect(stackProblems({ ...d, website: false, database: false }, [])).toEqual(['empty'])
    expect(stackProblems({ ...d, enabled: false, website: false, database: false }, [])).toEqual([])
  })
})

describe('existing database for a stack requirement', () => {
  const req = stack.requires![0]
  const db = (over: Record<string, unknown> = {}) => ({ id: 'db1', kind: 'database', status: 'online', database: { engine: 'mariadb', version: '11' }, ...over }) as unknown as S['Service']

  it('compares dotted versions numerically', () => {
    expect(versionAtLeast('11.8', '10.11')).toBe(true)
    expect(versionAtLeast('10.6', '10.11')).toBe(false)
    expect(versionAtLeast('10.11', '10.11')).toBe(true)
    expect(versionAtLeast('9', '10.11')).toBe(false)
    expect(versionAtLeast('1', null)).toBe(true)
  })

  it('offers only online databases of the same engine that are new enough', () => {
    expect(databaseFits(db(), req)).toBe(true)
    expect(databaseFits(db({ status: 'stopped' }), req)).toBe(false)
    expect(databaseFits(db({ database: { engine: 'postgres', version: '17' } }), req)).toBe(false)
    expect(databaseFits(db({ database: { engine: 'mariadb', version: '10.6' } }), req)).toBe(false)
    expect(databaseFits(db({ kind: 'website' }), req)).toBe(false)
  })
})

describe('stack editor tab and hidden inputs', () => {
  it('shows hint, help and example for the fields and warns when the variable is an input', async () => {
    const draft = draftFrom(detail({ stack, inputs: [{ key: 'DATABASE_URL', type: 'password', label: 'DB', required: true }] as VersionView['inputs'] }))
    const html = await render(StackTab, { modelValue: draft })
    expect(html).toContain('Startverzeichnis')
    expect(html).toContain('imagick')
    expect(html).toContain('Adressformat')
    expect(html).toContain('Diese Variable ist schon eine Eingabe')
    expect(html).toContain('DATABASE_URL')
  })

  it('a disabled stack shows only the switch', async () => {
    const html = await render(StackTab, { modelValue: draftFrom(detail()) })
    expect(html).toContain('Stack verwenden')
    expect(html).not.toContain('Startverzeichnis')
  })

  it('the input builder offers to hide an input that has a default', async () => {
    const html = await render(InputsBuilder, {
      modelValue: [{ key: 'REPO_URL', type: 'text', label: 'Repository', required: true, default: 'https://github.com/a/b', hidden: true }],
    })
    expect(html).toContain('Vor dem Kunden verbergen')
  })
})
