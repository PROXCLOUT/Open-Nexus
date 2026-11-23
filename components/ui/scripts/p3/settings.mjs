// Screenshot mocks for global settings and the Update-Center (Phase 3). The mock layer lives here only, never in app code.
// Usage from a runner:  import { install, shots } from './settings.mjs';  await install(page);  for (const s of shots) { await page.goto(base + s.path); await s.before?.(page); ... }
// Unmatched requests fall through (`route.fallback()`), so several install() functions can be combined.

const now = Date.now()
const iso = (offsetMin = 0) => new Date(now + offsetMin * 60_000).toISOString()
const day = (n) => new Date(now + n * 86_400_000).toISOString().slice(0, 10)

const page = (items) => ({ items, total: items.length, page: 1, perPage: 25 })

// A realistic subset of GET /system/settings/schema (field lists follow the section schemas of the contract).
const f = (section, path, type, extra = {}) => ({ path, type, labelKey: `settings.${section}.${path}.label`, hintKey: `settings.${section}.${path}.hint`, helpKey: `settings.${section}.${path}.help`, exampleKey: `settings.${section}.${path}.example`, ...extra })
const opt = (section, path, values) => values.map((value) => ({ value, labelKey: `settings.${section}.${path}.option.${value}` }))
const sec = (id, fields, extra = {}) => ({ id, titleKey: `settings.${id}.title`, hintKey: `settings.${id}.hint`, helpKey: `settings.${id}.help`, capability: 'settings.manage', sensitive: fields.some((x) => x.reauth), fields, ...extra })
const schema = {
  sections: [
    sec('general', [
      f('general', 'panelHostname', 'hostname', { reauth: true, required: true }), f('general', 'defaultLocale', 'locale'), f('general', 'timezone', 'timezone'),
      f('general', 'branding.productName', 'string', { required: true }), f('general', 'branding.logoUrl', 'url'), f('general', 'branding.accentColor', 'color'),
      f('general', 'branding.supportContact.email', 'email'), f('general', 'branding.supportContact.url', 'url'), f('general', 'branding.termsUrl', 'url'),
    ]),
    sec('customerDefaults', [
      f('customerDefaults', 'selfServiceSignup', 'boolean', { reauth: true, appliesTo: 'new_only' }), f('customerDefaults', 'defaultIsolation', 'enum', { appliesTo: 'new_only', options: opt('customerDefaults', 'defaultIsolation', ['standard', 'hardened', 'dedicated']) }),
      f('customerDefaults', 'defaultSecurityTier', 'enum', { appliesTo: 'new_only', options: opt('customerDefaults', 'defaultSecurityTier', ['standard', 'professional', 'enterprise']) }),
    ]),
    sec('mail', [
      f('mail', 'smtp.enabled', 'boolean', { reauth: true }), f('mail', 'smtp.host', 'hostname', { reauth: true, dependsOn: 'smtp.enabled' }), f('mail', 'smtp.port', 'integer', { min: 1, max: 65535, dependsOn: 'smtp.enabled' }),
      f('mail', 'smtp.security', 'enum', { options: opt('mail', 'smtp.security', ['none', 'starttls', 'tls']), dependsOn: 'smtp.enabled' }), f('mail', 'smtp.username', 'string', { reauth: true, dependsOn: 'smtp.enabled' }),
      f('mail', 'smtp.password', 'secret', { secret: true, reauth: true, dependsOn: 'smtp.enabled' }), f('mail', 'smtp.fromAddress', 'email', { dependsOn: 'smtp.enabled' }),
    ]),
    sec('security', [
      f('security', 'mfaPolicy.operator', 'enum', { reauth: true, options: opt('security', 'mfaPolicy.operator', ['recommended', 'required']) }), f('security', 'sessionMaxAgeHours', 'integer', { reauth: true, min: 1, max: 720 }),
      f('security', 'passwordPolicy.minLength', 'integer', { reauth: true, min: 12, max: 128 }), f('security', 'operatorIpAllowlist', 'cidr_list', { reauth: true }),
    ]),
    sec('updates', [
      f('updates', 'channel', 'enum', { options: opt('updates', 'channel', ['stable', 'candidate', 'edge']) }), f('updates', 'maintenance.window.start', 'time'), f('updates', 'maintenance.autoApplySecurity', 'boolean'),
      f('updates', 'customerAutoMax', 'enum', { options: opt('updates', 'customerAutoMax', ['off', 'security_only', 'minor']) }),
    ]),
    sec('legal', [f('legal', 'auditRetentionMonths', 'integer', { reauth: true, min: 12, max: 120 }), f('legal', 'pendingDeletionGraceDays', 'integer', { min: 1, max: 90, appliesTo: 'new_only' })]),
  ],
}
const sections = {
  general: { version: 4, panelHostname: 'panel.example.test', defaultLocale: 'de', timezone: 'Europe/Berlin', branding: { productName: 'Müller Hosting', logoUrl: null, accentColor: '#0F766E', supportContact: { email: 'support@example.test', url: null }, termsUrl: null } },
  customerDefaults: { version: 2, selfServiceSignup: false, defaultIsolation: 'standard', defaultSecurityTier: 'standard' },
  mail: { version: 7, smtp: { enabled: true, host: 'smtp.example.test', port: 587, security: 'starttls', username: 'panel', passwordSet: true, fromAddress: 'noreply@example.test' } },
  security: { version: 3, mfaPolicy: { operator: 'required' }, sessionMaxAgeHours: 168, passwordPolicy: { minLength: 12 }, operatorIpAllowlist: [] },
  updates: { version: 5, channel: 'stable', maintenance: { window: { start: '03:00' }, autoApplySecurity: true }, customerAutoMax: 'security_only' },
  legal: { version: 1, auditRetentionMonths: 12, pendingDeletionGraceDays: 7 },
}

const update = (over) => ({ targetId: 'sv1', targetType: 'service', componentId: 'php', componentKind: 'runtime', name: 'shop-app', fromVersion: '8.2.18', toVersion: '8.2.24', level: 'patch', security: true, breaking: false, summaryKey: 'software.summary.security_fix', downtime: 'short', backupRequired: false, trialInStagingAvailable: true, pinned: false, autoEligible: true, applicable: true, requiresOperator: false, publishedAt: iso(-600), notes: { de: 'Behebt eine Sicherheitslücke in der Bildverarbeitung.', en: 'Fixes a security issue in image processing.' }, ...over })
const updates = [
  update({}),
  update({ targetId: 'sv2', name: 'Blog', componentId: 'wordpress', componentKind: 'app_package', fromVersion: '6.4.3', toVersion: '6.5.2', level: 'minor', security: false, summaryKey: 'software.summary.new_version', downtime: 'none', backupRequired: true }),
  update({ targetId: 'sv3', name: 'shop-db', componentId: 'mariadb', componentKind: 'database', fromVersion: '10.11', toVersion: '11.4', level: 'major', security: false, breaking: true, summaryKey: 'software.summary.breaking', downtime: 'restart', backupRequired: true, trialInStagingAvailable: false, eolDate: day(120), notes: undefined }),
  update({ targetId: 'sv4', name: 'Altseite', componentId: 'php', fromVersion: '7.4.33', toVersion: '8.3.12', level: 'major', security: false, breaking: true, pinned: true, applicable: false, summaryKey: 'software.summary.eol', eolDate: day(-30), notes: undefined }),
]
const inventory = [
  { id: 'php', kind: 'runtime', name: 'PHP', installed: [{ version: '8.2.18', targets: 6, eolDate: day(300) }, { version: '7.4.33', targets: 1, eolDate: day(-30) }], latest: { version: '8.3.12', level: 'minor', publishedAt: iso(-3000) }, updatesAvailable: 7, security: true, eolDate: day(-30), eolStatus: 'eol', affectedProjects: 5, affectedServices: 7 },
  { id: 'mariadb', kind: 'database', name: 'MariaDB', installed: [{ version: '10.11', targets: 4 }], latest: { version: '11.4', level: 'major', publishedAt: iso(-9000) }, updatesAvailable: 4, security: false, eolDate: day(120), eolStatus: 'eol_soon', affectedProjects: 3, affectedServices: 4 },
  { id: 'node', kind: 'runtime', name: 'Node.js', installed: [{ version: '22.9', targets: 3 }], latest: null, updatesAvailable: 0, security: false, eolDate: null, eolStatus: 'supported', affectedProjects: 2, affectedServices: 3 },
  { id: 'platform', kind: 'platform', name: 'OpenNexus OS', installed: [{ version: '0.9.2', targets: 1 }], latest: { version: '0.9.3', level: 'patch', publishedAt: iso(-100) }, updatesAvailable: 1, security: true, eolDate: null, eolStatus: 'supported', affectedProjects: 0, affectedServices: 0 },
]
const policyView = { policy: { auto: 'security_only', pins: [{ componentId: 'php', version: '8.2.*' }], trialInStagingFirst: false, notifyDaysBefore: 3 }, effective: { auto: 'security_only', inheritedFrom: 'subscription' }, ceiling: 'minor' }
const plan = {
  action: 'software.update', destructive: false, resource: 'software', planHash: 'h1', maxBatch: 200,
  steps: [{ key: 'plan.software_update_item', params: { name: 'shop-app', component: 'php', from: '8.2.18', to: '8.2.24' } }, { key: 'plan.downtime_short' }, { key: 'plan.software_affected_services', params: { count: 1 } }],
  totals: { total: 2, wouldChange: 1, skipped: 1, forbidden: 0 },
  items: [{ id: 'sv1', name: 'shop-app', outcome: 'would_change', reason: null, preview: { from: '8.2.18', to: '8.2.24' }, warnings: [{ key: 'plan.downtime_short' }] }, { id: 'sv4', name: 'Altseite', outcome: 'skipped', reason: { code: 'software.pinned' } }],
}

const routes = {
  '/system/settings/schema': () => schema,
  '/system/updates': () => ({ current: '0.9.2', channel: 'stable', lastCheckedAt: iso(-90), feedValid: true, postponedUntil: iso(7 * 1440), autoApply: 'security_only', available: { version: '0.9.3', security: true, publishedAt: iso(-100), notes: { de: 'Sicherheitskorrekturen für den Proxy.' } } }),
  '/system/maintenance': () => ({ autoApplySecurity: true, window: { weekday: 2, start: '03:00', durationMinutes: 60, timezone: 'Europe/Berlin' } }),
  '/system/software': () => ({ ...page(inventory) }),
  '/software/updates': () => page(updates),
  '/subscriptions': () => page([{ id: 's1', name: 'Bäckerei Müller', customerId: 'c1', status: 'active' }]),
  '/subscriptions/s1/update-policy': () => policyView,
  '/overview': () => ({ audience: 'operator', counts: {}, alerts: [], recentJobs: [] }),
}

/** Registers the mocks for these pages (the runner supplies /me for the wanted role). */
export async function install(p) {
  await p.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url())
    const path = url.pathname.replace(/^\/api\/v1/, '')
    const method = route.request().method()
    const m = /^\/system\/settings\/([a-zA-Z]+)$/.exec(path)
    if (method === 'GET' && m && sections[m[1]]) return route.fulfill({ json: sections[m[1]] })
    if (method === 'POST' && path === '/software/updates/apply') return route.fulfill({ json: plan })
    const handler = routes[path]
    if (!handler || method !== 'GET') return route.fallback()
    return route.fulfill({ json: handler() })
  })
}

export const shots = [
  { name: 'settings-general', path: '/system/settings', full: true },
  { name: 'settings-general', path: '/system/settings', mobile: true },
  { name: 'settings-mail', path: '/system/settings?tab=mail', full: true },
  { name: 'settings-security', path: '/system/settings?tab=security', full: true },
  { name: 'updates-platform', path: '/system/updates', full: true },
  { name: 'updates-software', path: '/system/updates?tab=software', full: true },
  { name: 'updates-software', path: '/system/updates?tab=software', mobile: true },
  { name: 'software-plan', path: '/system/updates?tab=software', act: async (p) => { await p.getByRole('button', { name: 'Aktualisieren' }).first().click(); await p.waitForTimeout(800) } },
  { name: 'software-customer', path: '/software', as: 'owner', full: true },
  { name: 'software-customer', path: '/software', as: 'owner', mobile: true },
]
