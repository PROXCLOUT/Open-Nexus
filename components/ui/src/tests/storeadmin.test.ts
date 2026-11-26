import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import VersionDiff from '../components/store/VersionDiff.vue'
import InputsBuilder from '../components/store/InputsBuilder.vue'
import InputsForm from '../components/store/InputsForm.vue'
import LucideIconPicker from '../components/store/LucideIconPicker.vue'
import {
  clone, draftFrom, egressProblem, ICONS, inputValues, isDirty, lineDiff, listDiff, patchBody, sourceBody, sourceDraft,
  type Detail, type VersionView,
} from '../components/store/storeAdmin'

async function render(component: Component, props: Record<string, unknown> = {}) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

const version = (over: Partial<VersionView> = {}): VersionView => ({
  version: '1.0.0', digest: 'sha256:abc', sealed: true, createdAt: '2026-01-01T00:00:00Z', installations: 0, hasScripts: true,
  permissions: ['service.read'], egress: ['registry.example.org:443'],
  source: { type: 'script' }, inputs: [], resources: { memoryMB: 0, diskGB: 0, cpu: 0 }, scripts: { install: 'echo a\n', update: null, uninstall: null, healthcheck: null },
  scriptSha256: {}, timeoutSeconds: 300, runAs: 'project', ...over,
} as VersionView)

const detail = (head = version()): Detail => ({
  id: 'local.demo', kind: 'extension', name: 'Demo', description: null, icon: null, category: 'development', trust: 'local', status: 'draft', visibility: { mode: 'operators', planIds: [] },
  headVersion: '1.0.0', publishedVersion: null, versions: 1, installations: 0, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z', head,
} as Detail)

describe('store editor model', () => {
  it('a draft equals its source until something changes, and the patch holds only what changed', () => {
    const base = draftFrom(detail())
    const draft = clone(base)
    expect(isDirty(draft, base)).toBe(false)
    expect(patchBody(draft, base)).toEqual({})
    draft.name = 'Demo 2'
    draft.scripts.install = 'echo b\n'
    draft.scripts.update = 'echo up\n'
    draft.permissions.push('service.logs')
    expect(isDirty(draft, base)).toBe(true)
    expect(patchBody(draft, base)).toEqual({ name: 'Demo 2', scripts: { install: 'echo b\n', update: 'echo up\n' }, permissions: ['service.read', 'service.logs'] })
  })

  it('an emptied script is sent as null so the phase is removed', () => {
    const base = draftFrom(detail())
    const draft = clone(base)
    draft.scripts.install = '  \n'
    expect(patchBody(draft, base)).toEqual({ scripts: { install: null } })
  })

  it('sources round-trip between the form and the API shape', () => {
    const npm = { type: 'npm', package: '@acme/cli', version: '2.3.1', integrity: 'sha512-abc==' } as const
    expect(sourceBody(sourceDraft(npm as never))).toEqual(npm)
    const apt = { type: 'apt', package: 'imagemagick', version: '1', snapshot: '20261101T000000Z', sha256: 'ab', suite: 'trixie' } as const
    expect(sourceBody(sourceDraft(apt as never))).toEqual(apt)
    const compose = { type: 'compose', digest: `sha256:${'a'.repeat(64)}`, images: [{ name: 'nginx', digest: `sha256:${'b'.repeat(64)}` }] }
    expect(sourceBody(sourceDraft(compose as never))).toEqual(compose)
    const script = { type: 'script', git: { url: 'https://git.example.org/x.git', ref: 'v1' } }
    expect(sourceBody(sourceDraft(script as never))).toEqual(script)
    expect(sourceBody(sourceDraft(null))).toEqual({ type: 'script' })
  })

  it('line diff marks added and removed lines and nothing for equal text', () => {
    expect(lineDiff('a\nb\nc', 'a\nb\nc').every((l) => l.kind === 'same')).toBe(true)
    expect(lineDiff('a\nb\nc', 'a\nx\nc').filter((l) => l.kind !== 'same')).toEqual([{ kind: 'del', text: 'b' }, { kind: 'add', text: 'x' }])
    expect(lineDiff('', 'a').map((l) => l.kind)).toEqual(['add'])
    expect(listDiff(['a', 'b'], ['b', 'c'])).toEqual({ added: ['c'], removed: ['a'] })
  })

  it('mirrors the server rule for network targets: host and port, never port 25, never private', () => {
    expect(egressProblem('registry.example.org:443')).toBeNull()
    expect(egressProblem('*.example.org:443')).toBeNull()
    expect(egressProblem('example.org')).toBe('invalid')
    expect(egressProblem('mail.example.org:25')).toBe('port25')
    expect(egressProblem('mail.example.org:20-30')).toBe('port25')
    expect(egressProblem('10.0.0.5:443')).toBe('private')
    expect(egressProblem('db.internal:5432')).toBe('private')
    expect(egressProblem('localhost:80')).toBe('private')
    expect(egressProblem('example.org:70000')).toBe('invalid')
  })

  it('leaves empty input values out of the request', () => {
    expect(inputValues({ A: 'x', B: '', C: false, D: true })).toEqual({ A: 'x', C: false, D: true })
  })

  it('every icon of the picker is a component', () => {
    expect(Object.keys(ICONS).length).toBeGreaterThan(20)
    for (const [name, c] of Object.entries(ICONS)) expect(c, name).toBeTruthy()
  })
})

describe('store editor components render', () => {
  beforeAll(async () => { await setLocale('de') })

  it('the version diff shows grown rights as a consent warning and the script changes as text', async () => {
    const from = version()
    const to = version({ version: '1.0.1', permissions: ['service.read', 'service.logs'], egress: ['registry.example.org:443', 'cdn.example.org:443'], scripts: { install: 'echo <b>b</b>\n', update: null, uninstall: null, healthcheck: null } })
    const html = await render(VersionDiff, { from, to })
    expect(html).toContain('service.logs')
    expect(html).toContain('cdn.example.org:443')
    expect(html).toContain('ausdrücklich zustimmen')
    expect(html).toContain('echo &lt;b&gt;b&lt;/b&gt;') // text, never markup
    expect(html).not.toContain('<b>b</b>')
  })

  it('identical versions say so', async () => {
    expect(await render(VersionDiff, { from: version(), to: version() })).toContain('Keine Unterschiede')
  })

  it('the inputs builder gives every field a hint, help and example text', async () => {
    const html = await render(InputsBuilder, { modelValue: [{ key: 'SITE_TITLE', type: 'text', label: 'Titel', required: true, default: null }] })
    for (const word of ['Schlüssel', 'Beschriftung', 'Hinweis', 'Ausführliche Hilfe', 'Beispiel', 'Pflichtfeld', 'Standardwert']) expect(html).toContain(word)
    expect(html).toContain('Was ist das?')
  })

  it('the inputs builder shows the empty state and flags a bad key', async () => {
    expect(await render(InputsBuilder, { modelValue: [] })).toContain('Noch keine Eingaben')
    expect(await render(InputsBuilder, { modelValue: [{ key: 'bad key', type: 'text', label: 'x', required: false, default: null }] })).toContain('Nur Großbuchstaben')
  })

  it('the icon picker is a radio group with a none option', async () => {
    const html = await render(LucideIconPicker, { modelValue: 'package', label: 'Symbol', hint: 'Hinweis' })
    expect(html).toContain('role="radiogroup"')
    expect(html).toContain('Keins')
    expect(html).toContain('checked')
  })
})

describe('help links of inputs', () => {
  it('accepts https only, without credentials', async () => {
    const { isHttpsUrl } = await import('@/components/store/storeAdmin')
    expect(isHttpsUrl('https://github.com/settings/personal-access-tokens/new')).toBe(true)
    for (const bad of ['http://github.com', 'javascript:alert(1)', 'https://user:pw@github.com', 'data:text/html,x', 'github.com', '']) expect(isHttpsUrl(bad)).toBe(false)
  })
  it('drops empty rows and sends nothing for an input without links', async () => {
    const { cleanLinks } = await import('@/components/store/storeAdmin')
    expect(cleanLinks([{ label: ' A ', url: ' https://a.example ' }, { label: '', url: '' }])).toEqual([{ label: 'A', url: 'https://a.example' }])
    expect(cleanLinks([])).toBeUndefined()
    expect(cleanLinks(undefined)).toBeUndefined()
  })
  it('never sends a value for a hidden input', async () => {
    const { inputValues } = await import('@/components/store/storeAdmin')
    expect(inputValues({ REPO_URL: 'https://evil.example', TOKEN: 'x' }, [{ key: 'REPO_URL', hidden: true }, { key: 'TOKEN' }])).toEqual({ TOKEN: 'x' })
  })
})

describe('install form', () => {
  const fields = [
    { key: 'TOKEN', type: 'password', label: 'Token', required: true, links: [{ label: 'Erzeugen', url: 'https://github.com/settings/personal-access-tokens/new' }, { label: 'Böse', url: 'javascript:alert(1)' }] },
    { key: 'REPO_URL', type: 'text', label: 'Repo-Feld', required: true, hidden: true, default: null },
  ]
  it('shows help links in a new tab, never a javascript link, and never a hidden input', async () => {
    const html = await render(InputsForm, { fields, modelValue: {} })
    expect(html).toContain('href="https://github.com/settings/personal-access-tokens/new"')
    expect(html).toContain('target="_blank"')
    expect(html).toContain('rel="noopener noreferrer"')
    expect(html).not.toContain('javascript:')
    expect(html).not.toContain('Repo-Feld')
  })
  it('lets the editor edit links', async () => {
    const html = await render(InputsBuilder, { modelValue: [{ ...fields[0], links: (fields[0]?.links ?? []).slice(0, 1) }] })
    expect(html).toContain('github.com/settings/personal-access-tokens/new')
  })
})
