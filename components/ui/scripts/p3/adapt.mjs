// Screenshot mocks for the adapted existing views (Phase 3 model): projects, a failed service with diagnosis,
// a deployment in the observation phase, backups with plan impact. Mock layer lives here only, never in app code.
// Usage from a runner:  import { install, shots } from './adapt.mjs';  await install(page);  for (const s of shots) { await page.goto(base + s.path); await s.before?.(page); ... }
// Unmatched requests fall through (`route.fallback()`), so several install() functions can be combined.

const now = Date.now()
const iso = (offsetMin = 0) => new Date(now + offsetMin * 60_000).toISOString()

const OPERATOR_CAPS = ['system.read', 'system.update', 'customer.create', 'customer.read', 'subscription.read', 'project.read', 'service.read', 'service.manage', 'service.control', 'service.deploy', 'service.logs', 'service.env.read', 'domain.read', 'domain.manage', 'backup.read', 'backup.manage', 'help.read', 'automation.read', 'ai.use', 'node.manage', 'serviceplan.manage']

const me = { id: 'u1', email: 'betrieb@example.test', name: 'Betrieb', locale: 'de', memberships: [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: OPERATOR_CAPS }], capabilities: OPERATOR_CAPS }
const project = { id: 'p1', subscriptionId: 's1', subscriptionName: 'Bäckerei Müller', customerId: 'c1', customerName: 'Müller GmbH', name: 'webshop', slug: 'webshop', nodeId: 'n1', nodeName: 'atlas', status: 'active', isolation: 'standard', limits: { cpu: 2, memoryMB: 2048, diskGB: 20, maxServices: 10, maxDomains: 5, maxDatabases: 3, backupRetentionDays: 14 }, limitOverrides: {}, usage: { services: 2, domains: 1, memoryMB: 900, diskGB: 4 }, environmentCount: 2, permissions: OPERATOR_CAPS, createdAt: iso(-9000) }
const envs = [
  { id: 'e1', projectId: 'p1', subscriptionId: 's1', kind: 'production', name: 'production', cellId: 'c-01', status: 'active', limits: {}, usage: {}, permissions: OPERATOR_CAPS, createdAt: iso(-9000) },
  { id: 'e2', projectId: 'p1', subscriptionId: 's1', kind: 'staging', name: 'staging', cellId: 'c-02', status: 'active', limits: {}, usage: {}, permissions: OPERATOR_CAPS, createdAt: iso(-5000) },
]
const diagnosis = {
  state: 'deployment.restart_loop', causeKey: 'error_state.deployment.restart_loop.cause', params: { restarts: 5, seconds: 60 },
  evidence: [
    { source: 'service:logs', time: iso(-6), text: 'Error: connect ECONNREFUSED db:5432' },
    { source: 'service:logs', time: iso(-5), text: 'npm ERR! code ELIFECYCLE' },
  ],
  nextStep: { actionId: 'service.rollback', key: 'error_state.deployment.restart_loop.next', call: { operationId: 'rollbackService', method: 'POST', path: '/services/sv1/rollback', body: { deploymentId: 'd0' } } },
}
const service = (over = {}) => ({ id: 'sv1', subscriptionId: 's1', projectId: 'p1', environmentId: 'e1', name: 'shop-app', kind: 'app', status: 'error', url: 'https://shop.example.org', health: { status: 'unhealthy', checkedAt: iso(-1), state: 'failed', restarts: 5, checks: [{ name: 'http', ok: false, detail: '502' }] }, currentDeploymentId: 'd0', pendingRedeploy: false, app: { source: { type: 'git', url: 'https://git.example.org/shop.git', branch: 'main' }, build: 'auto', dockerfilePath: 'Dockerfile', composeFile: 'compose.yaml', port: 8080, healthCheck: { path: '/healthz', expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60 }, exclusiveVolume: false }, diagnosis, permissions: OPERATOR_CAPS, createdAt: iso(-4000), ...over })
const page = (items) => ({ items, total: items.length, page: 1, perPage: 25 })
const deployments = [
  { id: 'd1', serviceId: 'sv1', ref: 'main', revision: 'a1b2c3d4e5f6', status: 'verifying', backupId: 'b1', health: { checkPath: '/healthz', observeSeconds: 60, observedFor: 38, restarts: 0, status: 'passing' }, provenance: { commit: 'a1b2c3d4e5f60718', imageDigest: 'sha256:9f2c1e0a77d3', sbomRef: 'sbom-d1', trigger: 'webhook', actor: { type: 'automation', id: 'git-push' } }, diagnosis: null, createdAt: iso(-3), finishedAt: null },
  { id: 'd0', serviceId: 'sv1', ref: 'main', revision: '0f9e8d7c6b5a', status: 'rolled_back', backupId: null, health: { checkPath: '/healthz', observeSeconds: 60, observedFor: 0, restarts: 5, status: 'failing' }, provenance: { commit: '0f9e8d7c6b5a4433', trigger: 'manual', actor: { type: 'user', id: 'u1' } }, diagnosis, createdAt: iso(-60), finishedAt: iso(-58) },
]

const routes = {
  '/me': () => me,
  '/projects': () => page([project]),
  '/projects/p1': () => project,
  '/projects/p1/environments': () => page(envs),
  '/services': () => page([service(), service({ id: 'sv2', name: 'shop-db', kind: 'database', status: 'online', diagnosis: null, url: null, app: undefined, database: { engine: 'mariadb', version: '11', connection: { host: 'db', port: 3306, database: 'shop', username: 'shop' }, passwordRotatedAt: null } })]),
  '/services/sv1': () => service(),
  '/services/sv1/health': () => ({ status: 'unhealthy', checkedAt: iso(-1), checks: [{ name: 'http', ok: false, detail: '502 Bad Gateway' }] }),
  '/services/sv1/deployments': () => page(deployments),
  '/store': () => page([{ id: 'wordpress', kind: 'template', name: 'WordPress', category: 'cms', descriptionKey: 'catalog.wordpress.description', version: '6.7', trust: 'official', channel: 'stable', inputs: [{ key: 'adminEmail', type: 'email', required: true }] }]),
  '/backups': () => page([{ id: 'b1', subscriptionId: 's1', projectId: 'p1', environmentId: 'e1', label: 'vor Deployment', kind: 'pre-deploy', consistency: 'crash', status: 'ready', sizeBytes: 52_000_000, restoreTestedAt: iso(-1400), restoreTestResult: 'passed', createdAt: iso(-1500) }]),
  '/domains': () => page([]),
  '/help-requests': () => page([]),
  '/overview': () => ({ audience: 'operator', counts: {}, alerts: [], recentJobs: [] }),
}

/** Registers the mocks for this page. */
export async function install(p) {
  await p.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url())
    const path = url.pathname.replace(/^\/api\/v1/, '')
    const handler = routes[path]
    if (!handler || route.request().method() !== 'GET') return route.fallback()
    return route.fulfill({ json: handler() })
  })
}

export const shots = [
  { name: 'projects-list', path: '/projects' },
  { name: 'service-failed-diagnosis', path: '/services/sv1' },
  { name: 'service-deployment-verifying', path: '/services/sv1?tab=deployments' },
  { name: 'services-list', path: '/services' },
  { name: 'backups', path: '/backups' },
]
