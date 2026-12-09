// UX audit screenshots: every top-level page and the main detail pages for operator / developer / customer, desktop + mobile.
// The mock layer lives only here (never in app code): realistic demo data, unknown GETs answer an empty page.
// Usage: PW=<playwright dir> OUT=<dir> BASE=http://127.0.0.1:5185 [ONLY=operator,customer] [FILTER=project] node scripts/ux-shots.mjs
import { createRequire } from 'node:module'
import { mkdirSync } from 'node:fs'

const { chromium } = createRequire((process.env.PW ?? '.') + '/')('playwright')
const out = process.env.OUT ?? '/tmp/ux-shots'
const base = process.env.BASE ?? 'http://127.0.0.1:5185'
const only = process.env.ONLY?.split(',')
const filter = process.env.FILTER
mkdirSync(out, { recursive: true })

const now = Date.now()
const iso = (d) => new Date(now + d * 86_400_000).toISOString()
const OPERATOR = ['system.read', 'system.update', 'customer.create', 'customer.read', 'customer.update', 'customer.suspend', 'customer.delete', 'serviceplan.manage', 'serviceplan.read', 'node.manage', 'subscription.read', 'subscription.create', 'subscription.update', 'subscription.limits', 'subscription.suspend', 'subscription.delete', 'project.read', 'project.create', 'project.manage', 'project.move', 'project.delete', 'service.read', 'service.manage', 'service.control', 'service.deploy', 'service.logs', 'service.env.read', 'domain.read', 'domain.manage', 'backup.read', 'backup.manage', 'automation.read', 'automation.manage', 'ai.use', 'ai.manage', 'help.read', 'help.manage', 'help.create', 'security.read', 'security.manage', 'security.quarantine', 'audit.manage', 'settings.read', 'settings.manage', 'billing.read', 'billing.manage', 'software.read', 'software.update', 'extension.read', 'extension.manage']
const OWNER = ['subscription.read', 'project.read', 'project.create', 'project.manage', 'service.read', 'service.manage', 'service.control', 'domain.read', 'domain.manage', 'backup.read', 'backup.manage', 'help.read', 'help.create', 'ai.use', 'billing.read', 'billing.checkout', 'software.read', 'extension.read', 'subscription.members.manage', 'customer.read']
const DEV = [...OWNER.filter((c) => c !== 'billing.read' && c !== 'billing.checkout'), 'service.deploy', 'service.logs', 'service.env.read', 'automation.read', 'automation.manage', 'ai.keys.manage']
const ME = {
  operator: { name: 'Admin', email: 'admin@example.test', capabilities: OPERATOR, memberships: [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: [] }] },
  developer: { name: 'Dana Dev', email: 'dev@example.test', capabilities: [], memberships: [{ scope: 'subscription', id: 's1', name: 'Hosting Premium', role: 'developer', capabilities: DEV }] },
  customer: { name: 'Karl Kunde', email: 'kunde@example.test', capabilities: [], memberships: [{ scope: 'customer', id: 'c1', name: 'Bäckerei Müller', role: 'owner', capabilities: OWNER }] },
}
const limits = { cpu: 2, memoryMB: 2048, diskGB: 20, maxServices: 10, maxDomains: 5, maxDatabases: 3, backupRetentionDays: 14 }
const usage = { cpuPercent: 18, memoryMB: 820, diskGB: 6, services: 3, domains: 2, databases: 1 }
const perms = ['subscription.update', 'project.manage', 'service.manage', 'domain.manage', 'backup.manage']
const page = (items) => ({ items, total: items.length, page: 1, perPage: 25 })
const customers = ['Bäckerei Müller', 'Atelier Weiß', 'Praxis Dr. Keller', 'Autohaus Schmidt', 'Garten & Mehr'].map((name, i) => ({ id: `c${i + 1}`, name, kind: i % 2 ? 'person' : 'company', contactEmail: `kontakt@kunde${i + 1}.example`, locale: 'de', status: i === 3 ? 'suspended' : 'active', summary: { subscriptions: 1 + (i % 2), services: 3 + i, domains: 2, users: 2 }, permissions: ['customer.update'], createdAt: iso(-200 + i * 20) }))
const subs = ['Hosting Premium', 'Hosting Start', 'Agentur Pro', 'Hosting Premium', 'Hosting Start', 'Shop Business'].map((name, i) => ({ id: `s${i + 1}`, customerId: `c${(i % 5) + 1}`, customerName: customers[i % 5].name, planId: 'pl1', planName: name, name: `${name} ${i < 3 ? '' : 'II'}`.trim(), status: i === 3 ? 'suspended' : 'active', billingStatus: 'ok', isolation: 'hardened', securityTier: 'standard', limits, limitOverrides: {}, usage, projectCount: 2, permissions: perms, createdAt: iso(-120 + i * 9) }))
const projects = [['p1', 'Webshop Müller', 's1'], ['p2', 'Blog Atelier', 's1'], ['p3', 'Altes Intranet', 's2'], ['p4', 'Praxis-Website', 's3']].map(([id, name, sid]) => ({ id, subscriptionId: sid, subscriptionName: subs.find((s) => s.id === sid).name, customerId: 'c1', customerName: 'Bäckerei Müller', name, slug: id, nodeId: 'n1', nodeName: 'node-01', status: id === 'p3' ? 'pending_deletion' : 'active', isolation: 'hardened', limits, limitOverrides: {}, usage, environmentCount: 2, permissions: ['project.read', 'project.manage', 'project.delete', 'project.move'], createdAt: iso(-60), purgeAfter: id === 'p3' ? iso(3) : undefined }))
const envs = [['e1', 'production', 'Produktion'], ['e2', 'staging', 'Staging']].map(([id, kind, name]) => ({ id, projectId: 'p1', subscriptionId: 's1', kind, name, branch: null, cellId: `c-01J${id}XYZ`, status: 'active', limits: { cpu: 1, memoryMB: 1024, diskGB: 10 }, usage, permissions: ['project.manage'], createdAt: iso(-30) }))
const kinds = ['website', 'app', 'database', 'catalog', 'website', 'app']
const services = ['shop-frontend', 'shop-api', 'shop-db', 'wordpress-blog', 'landing', 'worker'].map((name, i) => ({ id: `sv${i + 1}`, subscriptionId: 's1', projectId: i < 3 ? 'p1' : 'p2', environmentId: 'e1', name, kind: kinds[i], status: ['online', 'online', 'online', 'stopped', 'error', 'deploying'][i], url: `https://${name}.example`, health: { status: 'healthy' }, currentDeploymentId: 'd1', permissions: ['service.read', 'service.control', 'service.manage', 'service.deploy'], createdAt: iso(-20 - i) }))
const domains = ['shop-mueller.example', 'www.shop-mueller.example', 'blog-atelier.example', 'praxis-keller.example'].map((hostname, i) => ({ id: `d${i + 1}`, hostname, subscriptionId: 's1', projectId: 'p1', environmentId: 'e1', serviceId: i < 3 ? `sv${i + 1}` : null, certificate: ['active', 'active', 'pending', 'failed'][i], verification: { status: i === 3 ? 'pending' : 'verified', txtName: '_nx', txtValue: 'abc', checkedAt: null }, dnsTarget: { type: 'A', value: '203.0.113.10' }, createdAt: iso(-10) }))
const backups = [0, 1, 2, 3, 4].map((i) => ({ id: `b${i + 1}`, subscriptionId: 's1', projectId: 'p1', environmentId: 'e1', serviceId: `sv${(i % 3) + 1}`, consistency: 'crash', label: `Nächtliche Sicherung ${i + 1}`, kind: i ? 'scheduled' : 'manual', status: i === 3 ? 'failed' : 'ready', sizeBytes: 120_000_000 * (i + 1), restoreTestedAt: i < 2 ? iso(-i - 1) : null, restoreTestResult: i < 2 ? 'passed' : null, createdAt: iso(-i - 1) }))
const jobs = ['service.deploy', 'backup.create', 'service.restart'].map((type, i) => ({ id: `j${i}`, type, status: ['succeeded', 'running', 'failed'][i], resource: { type: 'service', id: 'sv1' }, createdAt: iso(-0.1 * (i + 1)) }))
const plans = ['Start', 'Premium', 'Agentur', 'Business'].map((name, i) => ({ id: `pl${i + 1}`, name, description: 'Für kleine Projekte', isolation: 'hardened', securityTier: 'standard', limits, priceMonthlyCents: 900 * (i + 1), currency: 'EUR', visible: true, subscriptionCount: 3 + i, createdAt: iso(-300) }))
const nodes = ['node-01', 'node-02'].map((name, i) => ({ id: `n${i + 1}`, name, status: i ? 'offline' : 'online', roles: ['cell-host'], local: !i, address: `10.0.0.${i + 1}`, version: '1.4.0', healthy: !i, cpuCount: 4, memoryTotalMB: 16384, memoryUsedMB: i ? 15800 : 6200, uptimeSeconds: 86400 * 12, cells: 7, lastSeenAt: iso(-0.001) }))
const audit = Array.from({ length: 12 }, (_, i) => ({ schema_version: 1, event_id: `ev${i}`, seq: i + 1, prev_hash: 'a', hash: 'b', timestamp: iso(-i / 10), layer: 'control_plane', severity: 'info', category: 'resource', action: ['service.deploy', 'project.create', 'domain.verify'][i % 3], result: i === 4 ? 'failure' : 'success', actor: { type: 'user', id: 'u1' }, source: {}, request_id: `r${i}`, resource: { type: 'service', id: 'sv1' } }))
const help = [{ id: 'h1', subscriptionId: 's1', serviceId: null, subject: 'Domain zeigt Zertifikatsfehler', message: 'Seit heute früh.', status: 'open', reply: null, createdAt: iso(-1), updatedAt: iso(-1) }]
const providers = ['Lokales Modell', 'Anthropic'].map((name, i) => ({ id: `ai${i}`, type: i ? 'anthropic' : 'ollama', name, location: i ? 'external' : 'local', enabled: true, status: 'ok', apiKeySet: !!i, modelCount: 3, createdAt: iso(-30) }))
const autom = [{ id: 'a1', name: 'Nächtliche Sicherung prüfen', description: 'Prüft Sicherungen', enabled: true, scope: 'subscription', subscriptionId: 's1', trigger: { type: 'schedule', cron: '0 3 * * *' }, steps: [], lastRunAt: iso(-1), lastRunStatus: 'succeeded', permissions: ['automation.manage'], createdAt: iso(-20) }]
const store = [['wordpress', 'template', 'WordPress', 'cms'], ['ghost', 'template', 'Ghost', 'cms'], ['uptime', 'extension', 'Uptime-Karte', 'monitoring']].map(([id, kind, name, category]) => ({ id, kind, name, category, descriptionKey: 'x', version: '1.0', trust: 'verified', publisher: 'Nexus', channel: 'stable', inputs: [], manifest: null }))

const overview = (role) => role === 'operator'
  ? { audience: 'operator', counts: { customers: 5, subscriptions: 6, projects: 4, services: 6, domains: 4, nodes: 2, nodesOffline: 1, openFindings: 3, activeQuarantines: 0, pendingApprovals: 2, openHelpRequests: 1, unreadNotifications: 2 }, alerts: [{ key: 'alerts.node_offline', params: { name: 'node-02' }, severity: 'critical', link: '/system/nodes' }, { key: 'alerts.cert_failed', params: { hostname: 'praxis-keller.example' }, severity: 'warning', link: '/domains' }], recentJobs: jobs, updates: { current: '1.4.0', available: null } }
  : { audience: 'member', counts: { subscriptions: 1, projects: 2, services: 6, domains: 4, openHelpRequests: 1 }, alerts: [], recentJobs: jobs, subscriptions: subs.slice(0, 1).map((s) => ({ id: s.id, name: s.name, status: 'active', services: { total: 6, online: 4, error: 1 }, usage })) }

async function install(pg, role) {
  await pg.route('**/api/v1/**', async (route) => {
    const req = route.request()
    const p = new URL(req.url()).pathname.replace('/api/v1', '')
    const get = req.method() === 'GET'
    const json = (body, status = 200) => route.fulfill({ status, json: body })
    if (!get) return json({ type: 'about:blank', status: 501, title: 'Nicht verfügbar', code: 'not_implemented', params: {} }, 501)
    const by = (list, id) => list.find((x) => x.id === id) ?? list[0]
    let m
    if (p === '/me') return json({ id: 'u1', locale: 'de', security: { mfaEnabled: true, mfaRequired: false, passkeys: 0 }, ...ME[role] })
    if (p === '/overview') return json(overview(role))
    if (p === '/customers') return json(page(customers))
    if ((m = p.match(/^\/customers\/(\w+)$/))) return json(by(customers, m[1]))
    if (p === '/subscriptions') return json(page(subs))
    if ((m = p.match(/^\/subscriptions\/(\w+)$/))) return json(by(subs, m[1]))
    if (p === '/projects') return json(page(projects))
    if ((m = p.match(/^\/projects\/(\w+)$/))) return json(by(projects, m[1]))
    if (/^\/projects\/\w+\/environments$/.test(p)) return json(page(envs))
    if ((m = p.match(/^\/environments\/(\w+)$/))) return json(by(envs, m[1]))
    if (p === '/services') return json(page(services))
    if ((m = p.match(/^\/services\/(\w+)$/))) return json(by(services, m[1]))
    if (p === '/domains') return json(page(domains))
    if (p === '/backups') return json(page(backups))
    if (p === '/jobs') return json(page(jobs))
    if (p === '/help-requests') return json(page(help))
    if (p === '/service-plans' || p === '/plans') return json(page(plans))
    if (p === '/system/nodes') return json(page(nodes))
    if (p === '/audit/events' || p === '/audit') return json(page(audit))
    if (p === '/ai/providers') return json(page(providers))
    if (p === '/automations') return json(page(autom))
    if ((m = p.match(/^\/automations\/(\w+)$/))) return json(by(autom, m[1]))
    if (p === '/store') return json(page(store))
    if (p === '/notifications') return json(page(role !== 'operator' ? [] : [
      { id: 'nt1', key: 'events.node.offline', params: { name: 'node-02' }, severity: 'critical', audience: 'operator', link: '/system/nodes', createdAt: iso(-0.02) },
      { id: 'nt2', key: 'events.domain.cert_failed', params: { hostname: 'praxis-keller.example' }, severity: 'warning', audience: 'operator', link: '/domains', createdAt: iso(-0.2) },
      { id: 'nt3', key: 'events.update.available', params: { version: '1.5.0' }, severity: 'info', audience: 'operator', link: '/system/updates', createdAt: iso(-1.5) },
    ]))
    return json(page([]))
  })
}

const SHOTS = {
  operator: [
    ['home', '/'], ['customers', '/customers'], ['customer', '/customers/c1'], ['subscriptions', '/subscriptions'], ['subscription', '/subscriptions/s1'],
    ['subscription-services', '/subscriptions/s1?tab=services'], ['projects', '/projects'], ['project', '/projects/p1'], ['project-services', '/projects/p1?tab=services'],
    ['environment', '/environments/e1'], ['services', '/services'], ['service', '/services/sv1'], ['service-logs', '/services/sv1?tab=logs'], ['domains', '/domains'], ['backups', '/backups'],
    ['store', '/store'], ['software', '/software'], ['automations', '/automations'], ['ai', '/ai'], ['security', '/security'], ['world', '/world'], ['plans', '/plans'], ['servers', '/system/nodes'],
    ['updates', '/system/updates'], ['billing', '/billing'], ['settings', '/system/settings'], ['audit', '/system/audit'], ['help', '/help'],
  ],
  developer: [['home', '/'], ['subscriptions', '/subscriptions'], ['projects', '/projects'], ['project', '/projects/p1'], ['services', '/services'], ['service', '/services/sv1'], ['domains', '/domains'], ['backups', '/backups'], ['automations', '/automations'], ['ai', '/ai'], ['security', '/security']],
  customer: [['home', '/'], ['subscriptions', '/subscriptions'], ['subscription', '/subscriptions/s1'], ['projects', '/projects'], ['project', '/projects/p1'], ['services', '/services'], ['service', '/services/sv1'], ['domains', '/domains'], ['backups', '/backups'], ['help', '/help'], ['billing', '/billing']],
}

const browser = await chromium.launch()
for (const role of Object.keys(SHOTS)) {
  if (only && !only.includes(role)) continue
  for (const mobile of [false, true]) {
    const ctx = await browser.newContext({ viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, colorScheme: 'light', locale: 'de-DE' })
    await ctx.addInitScript(() => { try { sessionStorage.setItem('nexus.token', 'mock') } catch { /* ignore */ } })
    const pg = await ctx.newPage()
    await install(pg, role)
    for (const [name, path] of SHOTS[role]) {
      if (filter && !name.includes(filter)) continue
      try {
        await pg.goto(base + path)
        await pg.waitForTimeout(900)
        const overflow = await pg.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)
        await pg.screenshot({ path: `${out}/${role}-${name}-${mobile ? 'm' : 'd'}.png` })
        if (overflow && mobile) console.log('HSCROLL', role, name)
      } catch (e) { console.error(role, name, e.message) }
    }
    await ctx.close()
  }
}
await browser.close()
