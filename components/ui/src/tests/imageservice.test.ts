import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import ImageSourceForm from '../views/store-admin/ImageSourceForm.vue'
import ImageQuotaBars from '../components/ui/ImageQuotaBars.vue'
import { hasNoWorkload, imageOf, isImageService } from '../views/services/workload'
import { hiddenServiceSections } from '../views/services/serviceSections'
import {
  clone, examplePreset, DIGEST_RE, emptyImage, imageBody, imageDiskTotal, imageProblems, patchBody, sourceBody, sourceDraft, draftFrom, SOURCE_TYPES, type Detail, type ImageDraft,
} from '../components/store/storeAdmin'

async function render(component: Component, props: Record<string, unknown> = {}) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

const DIGEST = `sha256:${'a'.repeat(64)}`
const valid = (): ImageDraft => ({ ...examplePreset(), digest: DIGEST })

beforeAll(async () => { await setLocale('de') })

describe('image source draft', () => {
  it('is a source type of the editor', () => {
    expect(SOURCE_TYPES).toContain('image')
  })

  it('the example preset carries NO digest: it is resolved, never guessed, and the draft is not valid before', () => {
    const preset = examplePreset()
    expect(preset.digest).toBe('')
    expect(preset.trust).toBe('community')
    expect(imageProblems(preset)).toEqual(['digest'])
    expect(imageProblems(valid())).toEqual([])
    expect(DIGEST_RE.test(DIGEST)).toBe(true)
    expect(DIGEST_RE.test('sha256:abc')).toBe(false)
    expect(DIGEST_RE.test(`sha256:${'A'.repeat(64)}`)).toBe(false)
  })

  it('maps to the API shape of StoreItemSourceImage and back without loss', () => {
    const d = valid()
    const body = sourceBody({ ...sourceDraft(null), type: 'image', image: d }) as unknown as Record<string, any> // eslint-disable-line @typescript-eslint/no-explicit-any
    expect(body.type).toBe('image')
    expect(body.image).toEqual({ name: 'registry.gitlab.com/example/app', tag: 'latest', digest: DIGEST, trust: 'community' })
    expect(body.ports[0]).toEqual({ name: 'panel', proto: 'tcp', containerPort: 8443, public: false, upstream: 'https' })
    expect(body.ports[1]).toEqual({ name: 'game', proto: 'tcp', containerPort: 25565, public: true, publicPort: 25565 })
    expect(body.volumes).toHaveLength(5)
    expect(body.volumes[0]).toEqual({ name: 'servers', path: '/app/servers', sizeGB: 10 })
    expect(body.env).toEqual({ TZ: { input: 'TIMEZONE', default: 'Europe/Berlin' } })
    expect(body.resources).toEqual({ memoryMB: 4096, diskGB: 20, cpu: 2 })
    expect(body.network.egress).toContain('registry.example.com:443')
    expect(body.healthCheck).toEqual({ tcp: 8443 })
    expect(body.tlsInsecureInternal).toBe(true)
    expect(sourceDraft(body).image).toEqual(d)
  })

  it('leaves out an empty digest instead of inventing one', () => {
    const body = imageBody({ ...examplePreset() }) as unknown as { image: Record<string, unknown> }
    expect('digest' in body.image).toBe(false)
  })

  it('counts the system disk and all volumes against the quota', () => {
    expect(imageDiskTotal(valid())).toBe(20 + 10 + 5 + 1 + 1 + 3)
  })

  it('mirrors the server rules for volumes, ports, egress, resources and tls', () => {
    const bad = (mut: (d: ImageDraft) => void) => { const d = valid(); mut(d); return imageProblems(d) }
    expect(bad((d) => { d.name = 'Registry/X' })).toContain('name')
    expect(bad((d) => { d.digest = 'sha256:abc' })).toContain('digest')
    for (const path of ['data', '/data/', '/a/../b', '/a//b', '/']) expect(bad((d) => { d.volumes[0].path = path })).toContain('volume')
    expect(bad((d) => { d.volumes[0].sizeGB = '0' })).toContain('volume')
    expect(bad((d) => { d.ports[0].containerPort = '70000' })).toContain('port')
    expect(bad((d) => { d.ports[1].upstream = 'http' })).toContain('upstream')
    expect(bad((d) => { d.ports[0].upstream = '' })).toContain('tls')
    expect(bad((d) => { d.memoryMB = '10' })).toContain('resources')
    for (const host of ['*.example.com:443', 'example.org:1000-2000', 'mail.example.org:25', '10.0.0.5:443', 'example.org']) expect(bad((d) => { d.egress = host })).toContain('egress')
  })

  it('a changed image source ends up in the PATCH body, an unchanged one does not', () => {
    const detail = { id: 'local.example-app', kind: 'template', name: 'Example App', description: null, icon: null, category: 'other', trust: 'local', status: 'draft', visibility: { mode: 'operators', planIds: [] }, headVersion: '1.0.0', publishedVersion: null, versions: 1, installations: 0, createdAt: '', updatedAt: '', head: { version: '1.0.0', digest: 'x', sealed: false, createdAt: '', installations: 0, hasScripts: false, permissions: [], egress: [], source: sourceBody({ ...sourceDraft(null), type: 'image', image: valid() }), inputs: [], resources: { memoryMB: 0, diskGB: 0, cpu: 0 }, scripts: { install: null, update: null, uninstall: null, healthcheck: null }, scriptSha256: {}, timeoutSeconds: 300, runAs: 'project' } } as unknown as Detail
    const base = draftFrom(detail)
    expect(base.source.type).toBe('image')
    const draft = clone(base)
    expect(patchBody(draft, base)).toEqual({})
    draft.source.image.volumes[0].sizeGB = '12'
    expect(Object.keys(patchBody(draft, base))).toEqual(['source'])
  })
})

describe('image source form', () => {
  it('shows resolve button, trust badge and the community and tls warnings, with hint, help and example for fields', async () => {
    const html = await render(ImageSourceForm, { modelValue: valid() })
    expect(html).toContain('data-test="image-resolve"')
    expect(html).toContain('Digest auflösen')
    expect(html).toContain('data-test="image-trust"')
    expect(html).toContain('data-test="image-community-warning"')
    expect(html).toContain('data-test="image-tls-warning"')
    expect(html).toContain('Die Allowlist ist keine Vertrauenskontrolle')
    expect(html).toContain('Was ist das?')
    expect(html).toContain('sha256:')
    expect(html).not.toContain('data-test="image-problems"')
  })

  it('names what is missing for an unresolved preset', async () => {
    const html = await render(ImageSourceForm, { modelValue: examplePreset() })
    expect(html).toContain('data-test="image-problems"')
    expect(html).toContain('Der Digest fehlt')
  })

  it('shows no tls warning for a plain http template', async () => {
    const d = { ...emptyImage(), name: 'ghcr.io/x/y', digest: DIGEST }
    expect(await render(ImageSourceForm, { modelValue: d })).not.toContain('data-test="image-tls-warning"')
  })
})

describe('image service in the service views', () => {
  const image = { image: { name: 'ghcr.io/x/y', digest: DIGEST, trust: 'community' }, ports: [], volumes: [], resources: { memoryMB: 256, diskGB: 1, cpu: 0.5 } }
  const service = { kind: 'catalog', catalog: { catalogId: 'local.example-app', version: '1.0.0', image }, runtime: { kind: 'container' } } as never

  it('is a workload (start, stop, restart, logs), unlike a script template', () => {
    expect(isImageService(service)).toBe(true)
    expect(imageOf(service)?.image?.digest).toBe(DIGEST)
    expect(hasNoWorkload(service)).toBe(false)
    expect(hasNoWorkload({ kind: 'catalog', catalog: { catalogId: 'local.kiwi' }, runtime: null } as never)).toBe(true)
    expect(isImageService({ kind: 'app', catalog: null } as never)).toBe(false)
    expect(isImageService({ kind: 'catalog', catalog: { image: 'text' } } as never)).toBe(false) // only an object is a container spec
  })

  it('keeps the terminal, hides files (no file access into the instance)', () => {
    expect(hiddenServiceSections({ kind: 'catalog', catalog: { catalogId: 'local.example-app', image } })).toEqual(['files'])
    expect(hiddenServiceSections({ kind: 'app' })).toEqual([])
  })
})

describe('quota bars of the install plan', () => {
  const plan = (steps: { key: string; params?: Record<string, unknown> }[]) => ({ steps, destructive: false }) as never

  it('shows cpu, memory and storage against the plan from the step the server counted', async () => {
    const html = await render(ImageQuotaBars, { plan: plan([{ key: 'plan.image_quota', params: { cpu: 2.25, cpuMax: 4, memoryMB: 4352, memoryMax: 8192, diskGB: 41, diskMax: 50 } }]) })
    expect(html).toContain('data-test="image-quota"')
    expect(html).toContain('2.25 von 4')
    expect(html).toContain('4352 von 8192 MB')
    expect(html).toContain('41 von 50 GB')
    expect(html.match(/role="meter"/g)).toHaveLength(3)
  })

  it('shows nothing without the step', async () => {
    expect(await render(ImageQuotaBars, { plan: plan([{ key: 'plan.stack_binary' }]) })).not.toContain('image-quota')
  })
})

describe('texts', () => {
  const need = [
    'image.operator_only', 'image.registry_forbidden', 'image.unsupported_platform', 'image.too_large', 'image.pull_failed', 'image.digest_mismatch', 'host.modules_not_blocked', 'platform.image_unpinned',
    'incus.oci_unsupported', 'terminal.no_shell', 'container.volume_invalid', 'container.runtime_unsupported_tier', 'ports.forbidden',
    'plan.image_install', 'plan.image_community', 'plan.image_limits', 'plan.image_volume', 'plan.image_quota', 'plan.image_public_port', 'plan.image_egress', 'plan.image_panel_route',
    'plan.image_tls_internal', 'plan.store_publish_image', 'plan.store_publish_image_community', 'terminal.target.cell', 'terminal.target.service', 'terminal.no_shell.hint',
    'logs.untrusted', 'service.image.title', 'settings.store.registries.allowlist_not_trust', 'storeadmin.image.resolve',
  ]
  it.each(['de', 'en', 'fr', 'es'] as const)('every key of the container services exists in %s', async (lang) => {
    await setLocale(lang)
    for (const key of need) expect(i18n.global.te(key), `${lang}: ${key}`).toBe(true)
    await setLocale('de')
  })
})
