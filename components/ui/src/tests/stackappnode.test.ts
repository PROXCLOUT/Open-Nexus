import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import StackTab from '../views/store-admin/StackTab.vue'
import { draftFrom, emptyStack, stackBody, stackDraft, stackProblems, SYSTEM_PACKAGES, type Detail } from '../components/store/storeAdmin'
import { offeredServiceSections, serviceTabs } from '../views/services/serviceSections'
import type { S } from '../api/types'

const stack: S['StoreItemStack'] = {
  website: null, requires: [],
  app: { node: '22', startCommand: 'sh /srv/project/app/opennexus/start.sh', healthPath: '/api/health', urlAs: 'APP_URL' },
  systemPackages: ['libgbm1', 'libnss3'],
}

const detail = (): Detail => ({
  id: 'local.wwwa', kind: 'template', name: 'WWWAnalyzer', description: null, icon: null, category: 'other', trust: 'local', status: 'draft', visibility: { mode: 'operators', planIds: [] },
  headVersion: '1.0.0', publishedVersion: null, versions: 1, installations: 0, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z',
  head: { version: '1.0.0', digest: 'sha256:abc', sealed: false, createdAt: '2026-01-01T00:00:00Z', installations: 0, hasScripts: true, permissions: [], egress: [], source: { type: 'script' }, inputs: [],
    resources: { memoryMB: 0, diskGB: 0, cpu: 0 }, scripts: { install: 'echo a\n', update: null, uninstall: null, healthcheck: null }, scriptSha256: {}, timeoutSeconds: 1800, runAs: 'project', stack },
} as unknown as Detail)

beforeAll(() => setLocale('de'))

describe('stack with a Node.js app', () => {
  it('survives the round trip draft to API shape and back (port left empty, packages sorted)', () => {
    const d = stackDraft(stack)
    expect(d).toMatchObject({ enabled: true, app: true, website: false, appNode: '22', appStart: 'sh /srv/project/app/opennexus/start.sh', appPort: '', appHealth: '/api/health', appUrlAs: 'APP_URL', systemPackages: ['libgbm1', 'libnss3'] })
    expect(stackBody(d)).toEqual(stack)
    expect(stackBody({ ...d, appPort: '8080' })?.app?.port).toBe(8080)
    expect(stackBody({ ...d, systemPackages: ['libnss3', 'fonts-liberation'] })?.systemPackages).toEqual(['fonts-liberation', 'libnss3'])
    expect(stackBody({ ...d, systemPackages: [] })).not.toHaveProperty('systemPackages')
  })

  it('the app wins over a leftover website flag and old stacks keep their shape', () => {
    expect(stackBody({ ...stackDraft(stack), website: true })?.website).toBeNull()
    expect(stackBody({ ...emptyStack(), enabled: true })).not.toHaveProperty('app')
  })

  it('the allowlist offered in the editor is the one of the platform', () => {
    expect([...SYSTEM_PACKAGES]).toEqual([...SYSTEM_PACKAGES].sort())
    expect(SYSTEM_PACKAGES).toHaveLength(18)
  })

  it('finds what the server would refuse', () => {
    const d = stackDraft(stack)
    expect(stackProblems(d, [])).toEqual([])
    for (const bad of ['sh -c id', 'sh /etc/x.sh', 'sh /srv/project/../x.sh', 'sh /srv/project/a.sh b', 'bash /srv/project/a.sh', 'node a.js && id', '', 'yarn start']) {
      expect(stackProblems({ ...d, appStart: bad }, []), bad).toContain('app_start')
    }
    for (const ok of ['node dist/index.js', 'npm start', 'sh /srv/project/app/opennexus/start.sh']) expect(stackProblems({ ...d, appStart: ok }, []), ok).toEqual([])
    expect(stackProblems({ ...d, appPort: '80' }, [])).toContain('app_port')
    expect(stackProblems({ ...d, appHealth: 'x' }, [])).toContain('app_health')
    expect(stackProblems({ ...d, app: false, website: false, database: false }, [])).toEqual(['empty'])
  })

  it('the tab shows the app block, the start command and the package list', async () => {
    const app = createSSRApp({ render: () => h(StackTab, { modelValue: draftFrom(detail()) }) })
    app.use(i18n)
    const html = await renderToString(app)
    expect(html).toContain('Node.js-App anlegen')
    expect(html).toContain('Startbefehl')
    expect(html).toContain('libgbm1')
    expect(html).toContain('fonts-noto-color-emoji')
  })

  it('a Node.js app as web member of a stack app has no PHP tab', () => {
    const web = { id: 'w', role: 'website', kind: 'app' }
    const carrier = { kind: 'catalog', runtime: null, catalog: { catalogId: 'local.wwwa', version: '1.0.0' }, stack: { role: 'app', appServiceId: 'a', members: [web] } }
    const can = (...needed: string[]) => needed.length > 0
    expect(serviceTabs(carrier, { can, simple: false })).toEqual(['overview', 'logs', 'env', 'domains', 'settings'])
    expect(offeredServiceSections(carrier)).toEqual([])
    const php = { ...carrier, stack: { ...carrier.stack, members: [{ ...web, kind: 'website' }] } }
    expect(serviceTabs(php, { can, simple: false })).toContain('php')
  })
})
