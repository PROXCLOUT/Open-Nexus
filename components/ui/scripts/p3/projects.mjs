// Screenshot mocks for projects, environments, store (Phase 3). The dev API is still the Phase 2 control plane,
// so these endpoints are answered here, in the screenshot script only (never in app code).
// Usage from the runner: `import { shots, install } from './projects.mjs'`; `await install(page)`; then visit each `shots[].path`.
const now = Date.now()
const iso = (d) => new Date(now + d * 86_400_000).toISOString()
const usage = { cpuPercent: 18, memoryMB: 820, diskGB: 6, services: 3, domains: 2, databases: 1 }
const limits = { cpu: 2, memoryMB: 2048, diskGB: 20, maxServices: 10, maxDomains: 5, maxDatabases: 3, backupRetentionDays: 14 }
const project = (id, name, status, extra = {}) => ({
  id, subscriptionId: 's1', subscriptionName: 'Hosting Premium', customerId: 'c1', customerName: 'Müller GmbH', name, slug: name.toLowerCase().replace(/\W+/g, '-'), nodeId: 'n1', nodeName: 'node-01',
  status, isolation: 'hardened', limits, limitOverrides: {}, usage, environmentCount: 2, permissions: ['project.read', 'project.manage', 'project.delete', 'project.move'], createdAt: iso(-60), ...extra,
})
const projects = [project('p1', 'Webshop Müller', 'active'), project('p2', 'Blog Atelier', 'active', { environmentCount: 1 }), project('p3', 'Altes Intranet', 'pending_deletion', { purgeAfter: iso(3.4), environmentCount: 1 })]
const env = (id, kind, name, status = 'active', extra = {}) => ({ id, projectId: 'p1', subscriptionId: 's1', kind, name, branch: null, cellId: `c-01J${id.toUpperCase()}XYZ`, status, limits: { cpu: 1, memoryMB: 1024, diskGB: 10 }, usage, permissions: ['project.manage'], createdAt: iso(-30), ...extra })
const envs = [env('e1', 'production', 'Produktion'), env('e2', 'staging', 'Staging Herbst'), env('e3', 'preview', 'Neues Menü', 'active', { branch: 'feature/neues-menue', expiresAt: iso(5) })]
const ext = (id, name, extra = {}) => ({
  id, projectId: 'p1', environmentId: null, storeItemId: id, name, version: '1.2.0', digest: 'sha256:abc', class: 'declarative', trust: 'verified', status: 'active',
  grantedPermissions: ['service.read'], egress: [], updateAvailable: null, installedAt: iso(-20), installedBy: 'u1', permissions: ['extension.manage'], ...extra,
})
const exts = [ext('uptime', 'Uptime-Karte', { updateAvailable: { version: '1.3.0', digest: 'sha256:def', permissionsChanged: true } }), ext('notes', 'Projektnotizen', { trust: 'community', class: 'connector', status: 'removed', dataRetainedUntil: iso(12) })]
const storeItems = [
  { id: 'wordpress', kind: 'template', name: 'WordPress', category: 'cms', descriptionKey: 'catalog.wordpress.description', version: '6.7', trust: 'official', publisher: 'WordPress', channel: 'stable', inputs: [], minResources: { memoryMB: 512, diskGB: 5 }, databases: 1, manifest: null },
  { id: 'uptime', kind: 'extension', name: 'Uptime-Karte', category: 'monitoring', descriptionKey: 'x', version: '1.3.0', trust: 'verified', publisher: 'Nexus Labs', channel: 'stable', inputs: [], manifest: {
    id: 'nexus.uptime', name: 'Uptime-Karte', version: '1.3.0', class: 'declarative', publisher: 'Nexus Labs', source: { repository: 'https://example.invalid/uptime', commit: 'a1b2c3' }, license: 'AGPL-3.0-or-later',
    digest: 'sha256:def', compatibility: { opennexus: '>=1.0 <2.0', api: 'v1' }, permissions: ['service.read', 'event.read', 'notification.send'], network: { egress: ['status.example.com:443'] }, trust: 'verified', channel: 'stable', support: 'maintained' } },
  { id: 'notes', kind: 'extension', name: 'Projektnotizen', category: 'other', descriptionKey: 'x', version: '0.9.0', trust: 'community', publisher: null, channel: 'candidate', inputs: [], manifest: null },
]
const page = (items) => ({ items, total: items.length, page: 1, perPage: 25 })
const egress = { mode: 'strict', allow: ['api.example.com:443', '*.stripe.com:443'], inherited: false, effective: { mode: 'strict', allow: ['api.example.com:443', '*.stripe.com:443'], ceiling: 'project' }, updatedAt: iso(-2), updatedBy: 'u1' }

export const shots = [
  { name: 'projects-list', path: '/projects' },
  { name: 'project-overview', path: '/projects/p1' },
  { name: 'project-environments', path: '/projects/p1?tab=environments' },
  { name: 'project-extensions', path: '/projects/p1?tab=extensions' },
  { name: 'project-egress', path: '/projects/p1?tab=egress' },
  { name: 'project-settings-deleted', path: '/projects/p3?tab=settings' },
  { name: 'environment', path: '/environments/e2' },
  { name: 'store', path: '/store' },
  { name: 'store-extension', path: '/store/uptime' },
]

export async function install(pg) {
  await pg.route('**/api/v1/**', async (route) => {
    const req = route.request()
    const url = new URL(req.url())
    const p = url.pathname.replace('/api/v1', '')
    const get = req.method() === 'GET'
    const json = (body) => route.fulfill({ json: body })
    if (get && p === '/projects') return json(page(projects))
    if (get && /^\/projects\/p\d$/.test(p)) return json(projects.find((x) => x.id === p.slice(10)) ?? projects[0])
    if (get && /^\/projects\/p\d\/environments$/.test(p)) return json(page(envs))
    if (get && /^\/projects\/p\d\/extensions$/.test(p)) return json(page(exts))
    if (get && /^\/projects\/p\d\/egress$/.test(p)) return json(egress)
    if (get && /^\/environments\/e\d$/.test(p)) return json(envs.find((x) => x.id === p.slice(14)) ?? envs[0])
    if (get && /^\/environments\/e\d\/egress$/.test(p)) return json({ ...egress, inherited: true })
    if (get && p === '/store') return json(page(storeItems))
    if (get && /^\/store\//.test(p)) return json(storeItems.find((x) => p.endsWith(x.id)) ?? storeItems[1])
    if (get && p === '/subscriptions') return json(page([{ id: 's1', name: 'Hosting Premium', customerName: 'Müller GmbH', status: 'active', permissions: ['project.create'] }]))
    if (get && p === '/system/nodes') return json(page([{ id: 'n1', name: 'node-01' }, { id: 'n2', name: 'node-02' }]))
    return route.fallback()
  })
}
