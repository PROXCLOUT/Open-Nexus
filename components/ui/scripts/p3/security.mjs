// Screenshot mocks for the Sicherheit area (operator security center, customer security page, Protokoll).
// Contract with the runner:
//   import { shots, install } from './p3/security.mjs'
//   await install(page, role)           // role: 'operator' | 'owner'; registers page.route mocks (GET only for the new endpoints)
//   for (const s of shots) { await page.goto(base + s.url); ...; screenshot(s.name) }  (s.role selects the role passed to install)
const now = Date.now()
const iso = (minutes) => new Date(now - minutes * 60_000).toISOString()
const page_ = (items, extra = {}) => ({ items, total: items.length, page: 1, perPage: 25, ...extra })

export const OPERATOR_CAPS = ['system.read', 'system.update', 'security.read', 'security.manage', 'security.rules.manage', 'security.exceptions.manage', 'security.quarantine', 'security.quarantine.release', 'security.evidence.read', 'audit.manage', 'support.access.manage', 'subscription.read', 'help.read', 'service.read', 'project.read']
export const OWNER_CAPS = ['subscription.read', 'subscription.members.manage', 'security.read', 'support.access.manage', 'help.read', 'help.create', 'service.read', 'project.read']

const check = (ruleId, status, minutesAgo, text, mode = 'enforce') => ({ ruleId, titleKey: `security.rule.${ruleId}.title`, status, mode, checkedAt: minutesAgo == null ? null : iso(minutesAgo), evidence: text ? { source: 'check:' + ruleId, time: minutesAgo == null ? null : iso(minutesAgo), text } : null, findingId: status === 'critical' || status === 'warning' ? 'f1' : null })
const overview = {
  generatedAt: iso(0), freshnessMinutes: 120, activeQuarantines: 1, exceptions: 2,
  layers: [
    { layer: 'server', status: 'ok', checkedAt: iso(12), openFindings: { info: 0, warning: 0, critical: 0 }, checks: [
      check('node.identity_pinned', 'ok', 4, 'Node nx-01: Schlüssel entspricht dem registrierten (ed25519:9f3a…)'),
      check('audit.chain_intact', 'ok', 12, 'Ereignisse 1 bis 48213 geprüft, Kette lückenlos'),
      check('node.unexpected_ports', 'ok', null, null, 'warn'),
    ] },
    { layer: 'subscription', status: 'warning', checkedAt: iso(30), openFindings: { info: 1, warning: 2, critical: 0 }, checks: [
      check('mfa.required_for_admins', 'warning', 30, '2 von 9 Inhabern/Admins ohne MFA', 'warn'),
      check('token.max_ttl', 'ok', 30, 'Alle 14 aktiven Tokens laufen höchstens 90 Tage'),
    ] },
    { layer: 'project', status: 'critical', checkedAt: iso(45), openFindings: { info: 0, warning: 1, critical: 1 }, checks: [
      check('db.never_public', 'critical', 45, 'Port 5432 auf 203.0.113.7 von außen erreichbar (Projekt shop)'),
      check('backup.recent_and_tested', 'warning', 50, 'Letzte Sicherung vor 3 Tagen, Wiederherstellungstest vor 41 Tagen', 'warn'),
      check('tls.required', 'ok', 20, '12 Domains, alle mit gültigem Zertifikat (läuft frühestens in 23 Tagen ab)'),
    ] },
  ],
}
const findings = [
  { id: 'f1', fingerprint: 'a', ruleId: 'db.never_public', layer: 'project', severity: 'critical', status: 'open', titleKey: 'finding.db.never_public.title', whatHappened: { key: 'finding.db.never_public.what' }, scope: { layer: 'project', projectId: 'p1' }, evidence: [{ source: 'check:db.never_public', time: iso(45), text: 'tcp 203.0.113.7:5432 open' }], recommendedActions: [{ id: 'port.close', key: 'finding.action.port_close', requiresConfirm: true, destructive: false }, { id: 'cell.quarantine', key: 'finding.action.cell_quarantine', requiresConfirm: true, destructive: true }], owner: { type: 'role', id: 'operator', label: 'Betreiber' }, dueAt: iso(-60 * 24), exploited: true, occurrences: 3, firstSeenAt: iso(300), lastSeenAt: iso(45), createdAt: iso(300) },
  { id: 'f2', fingerprint: 'b', ruleId: 'mfa.required_for_admins', layer: 'subscription', severity: 'warning', status: 'open', titleKey: 'finding.mfa.required_for_admins.title', whatHappened: { key: 'finding.mfa.required_for_admins.what' }, scope: { layer: 'subscription', subscriptionId: 's1' }, evidence: [], recommendedActions: [], dueAt: iso(-60 * 72), exploited: false, occurrences: 1, firstSeenAt: iso(900), lastSeenAt: iso(30), createdAt: iso(900) },
  { id: 'f3', fingerprint: 'c', ruleId: 'backup.recent_and_tested', layer: 'project', severity: 'warning', status: 'acknowledged', titleKey: 'finding.backup.recent_and_tested.title', whatHappened: { key: 'finding.backup.recent_and_tested.what' }, scope: { layer: 'project', projectId: 'p1' }, evidence: [], recommendedActions: [], dueAt: iso(-60 * 48), exploited: false, occurrences: 1, firstSeenAt: iso(1500), lastSeenAt: iso(50), createdAt: iso(1500) },
]
const rules = ['db.never_public', 'egress.port25_blocked', 'mfa.required_for_admins', 'backup.recent_and_tested', 'compose.no_privileged', 'audit.chain_intact'].map((id, i) => ({
  id, layer: ['project', 'server', 'subscription', 'project', 'project', 'server'][i], titleKey: `security.rule.${id}.title`, descriptionKey: `security.rule.${id}.description`, kind: i % 2 ? 'preventive' : 'detective',
  defaultMode: ['enforce', 'enforce', 'warn', 'warn', 'enforce', 'enforce'][i], allowedModes: [['enforce', 'quarantine'], ['enforce', 'quarantine'], ['observe', 'warn', 'enforce'], ['observe', 'warn', 'enforce'], ['warn', 'enforce'], ['enforce', 'quarantine']][i],
  effectiveMode: ['enforce', 'enforce', 'warn', 'warn', 'enforce', 'enforce'][i], effectiveFrom: ['default', 'server', 'default', 'subscription', 'default', 'server'][i], exceptionAllowed: i !== 1, activeExceptions: i === 4 ? 1 : 0,
}))
const exceptions = [
  { id: 'e1', ruleId: 'compose.no_privileged', scope: { type: 'project', id: 'p2', name: 'Altanwendung' }, reason: 'Migration der Altanwendung bis zum 15., danach wieder sperren.', owner: { id: 'u1', email: 'admin@example.test' }, status: 'active', createdAt: iso(2000), expiresAt: new Date(now + 20 * 86_400_000).toISOString() },
]
const quarantine = {
  id: 'q1', scope: { type: 'project', id: 'p1', name: 'Webshop' }, status: 'awaiting_approval', reason: 'Unbekannter Prozess öffnet ausgehende Verbindungen.', trigger: 'manual', findingId: 'f1', startedAt: iso(240), startedBy: 'u1', evidenceCount: 2,
  timeline: ['network_cut', 'maintenance_page', 'frozen', 'evidence_filesystem', 'evidence_memory', 'sessions_revoked', 'secrets_marked', 'finding_created', 'restore_started', 'compare_done'].map((k, i) => ({ at: iso(240 - i * 9), key: `quarantine.step.${k}`, ok: true })),
  release: { requestedBy: 'u1', requestedAt: iso(60), backupId: 'b-01J9ZX', inPlace: false, comparison: { added: 3, removed: 0, modified: 12, truncated: false }, approved: null },
}
const evidence = [
  { id: 'ev1', quarantineId: 'q1', type: 'filesystem_snapshot', nodeId: 'n1', sizeBytes: 482_000_000, sha256: 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', createdAt: iso(238), retentionUntil: new Date(now + 90 * 86_400_000).toISOString() },
  { id: 'ev2', quarantineId: 'q1', type: 'memory_dump', nodeId: 'n1', sizeBytes: 2_100_000_000, sha256: '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', createdAt: iso(237), retentionUntil: new Date(now + 90 * 86_400_000).toISOString() },
]
const events = Array.from({ length: 12 }, (_, i) => ({
  schema_version: 1, event_id: `evt_${i}`, seq: 48213 - i, prev_hash: 'sha256:' + 'ab'.repeat(32), hash: 'sha256:' + 'cd'.repeat(32), timestamp: iso(i * 7), layer: i % 3 ? 'subscription' : 'server', severity: i === 2 ? 'warning' : 'info', category: i % 2 ? 'authentication' : 'security',
  action: ['session.revoked', 'auth.login', 'policy.violation', 'quarantine.started', 'support_access.used', 'settings.section.changed'][i % 6], result: i === 2 ? 'denied' : 'success', actor: { type: i % 5 === 4 ? 'support' : 'user', id: i % 5 === 4 ? 'support' : 'u' + i, on_behalf_of: null }, source: { ip: '198.51.100.' + i }, request_id: `req_${i}`, resource: { type: 'project', id: 'p1' }, metadata: { reason: 'Beispiel' },
}))
const verification = { ok: true, fromSeq: 47001, toSeq: 48213, events: 1213, checkedAt: iso(0), lastCheckpointSeq: 48200, offsite: { ok: true, lastExportedSeq: 48199, lagEvents: 14 } }
const checkpoints = [48200, 47600, 47000].map((seq, i) => ({ id: 'c' + i, seq, hash: 'sha256:' + 'ef'.repeat(32), at: iso(60 * (i + 1)), keyId: 'audit-2026-1', signature: 'AAAA', exportedAt: i === 0 ? null : iso(60 * i) }))
const exportCfg = { enabled: true, type: 's3', target: { endpoint: 'https://s3.eu-central-1.example.net', bucket: 'nexus-audit-kopie', region: 'eu-central-1', prefix: 'panel-1/' }, credentialsSet: true, deleteProtection: { verified: true, verifiedAt: iso(500), retentionDays: 365 }, lastExportedSeq: 48199 }

const mfa = { totp: { enabled: false, enrolledAt: null }, passkeys: 1, recoveryCodesRemaining: 0, required: true, requiredBy: 'tier' }
const sessions = [
  { id: 's1', current: true, device: { browser: 'Firefox 140', os: 'Linux' }, ip: '198.51.100.20', country: 'DE', method: 'password', mfa: true, createdAt: iso(120), lastSeenAt: iso(0), expiresAt: iso(-600) },
  { id: 's2', current: false, device: { browser: 'Safari', os: 'iPhone' }, ip: '203.0.113.44', country: 'AT', method: 'passkey', mfa: true, createdAt: iso(5000), lastSeenAt: iso(300), expiresAt: iso(-600) },
]
const logins = [
  { id: 'l1', at: iso(120), result: 'success', method: 'password', ip: '198.51.100.20', device: { browser: 'Firefox 140', os: 'Linux' } },
  { id: 'l2', at: iso(400), result: 'failed', method: 'password', ip: '192.0.2.99', device: { browser: 'Chrome', os: 'Windows' }, reason: 'auth.invalid_credentials' },
  { id: 'l3', at: iso(5000), result: 'success', method: 'passkey', ip: '203.0.113.44', device: { browser: 'Safari', os: 'iPhone' } },
]
const passkeys = [{ id: 'pk1', name: 'Büro-Laptop', createdAt: iso(20000), lastUsedAt: iso(120) }]
const tokens = [{ id: 't1', name: 'Deploy aus der Pipeline', prefix: 'nxt_ab12', capabilities: ['service.deploy', 'service.read'], status: 'active', createdAt: iso(3000), expiresAt: new Date(now + 20 * 86_400_000).toISOString(), lastUsedAt: iso(60) }]
const grants = [
  { id: 'g1', subscriptionId: 's1', scope: { type: 'project', id: 'p1', name: 'Webshop' }, reason: 'Fehler beim Bestellformular suchen', contentTypes: ['logs', 'env'], status: 'active', grantedBy: { type: 'customer', id: 'u2', email: 'inhaber@example.test' }, createdAt: iso(30), expiresAt: new Date(now + 30 * 60_000).toISOString(), useCount: 4, lastUsedAt: iso(5) },
  { id: 'g2', subscriptionId: 's1', scope: { type: 'subscription', id: 's1', name: 'Bäckerei Müller' }, reason: 'Störung der Datenbank', contentTypes: ['database'], status: 'pending', grantedBy: { type: 'operator', id: 'op1', email: 'betreiber@example.test' }, createdAt: iso(10), expiresAt: new Date(now + 120 * 60_000).toISOString(), useCount: 0 },
]
const members = [
  { userId: 'u2', email: 'inhaber@example.test', name: 'Erika Müller', role: 'developer', status: 'active', createdAt: iso(30000) },
  { userId: 'u3', email: 'redaktion@example.test', name: 'Paul Redakteur', role: 'editor', status: 'active', createdAt: iso(20000) },
]
const subs = [{ id: 's1', customerId: 'c1', customerName: 'Bäckerei Müller', planId: 'pl1', name: 'Bäckerei Müller', status: 'active', isolation: 'standard', securityTier: 'standard', limits: {}, limitOverrides: {}, usage: {}, projectCount: 1, permissions: [], createdAt: iso(40000) }]

export async function install(page, role = 'operator') {
  const caps = role === 'operator' ? OPERATOR_CAPS : OWNER_CAPS
  const json = (route, body, status = 200) => route.fulfill({ status, json: body })
  await page.route('**/api/v1/me', async (r) => {
    if (r.request().method() !== 'GET') return r.fallback()
    return json(r, {
      id: role === 'operator' ? 'op1' : 'u2', email: role === 'operator' ? 'betreiber@example.test' : 'inhaber@example.test', name: role === 'operator' ? 'Olga Betreiber' : 'Erika Müller', locale: 'de',
      memberships: role === 'operator' ? [{ scope: 'platform', id: null, role: 'operator', capabilities: caps }] : [{ scope: 'customer', id: 'c1', name: 'Bäckerei Müller', role: 'owner', capabilities: caps }],
      capabilities: role === 'operator' ? caps : [], security: { mfaEnabled: false, mfaRequired: true, passkeys: 1 },
    })
  })
  const routes = {
    '/security/overview': overview, '/security/findings': page_(findings), '/security/rules': page_(rules), '/system/policy-exceptions': page_(exceptions),
    '/security/quarantines': page_([quarantine]), '/security/evidence': page_(evidence), '/system/audit': page_(events, { perPage: 50, total: 48213 }),
    '/system/audit/verify': verification, '/system/audit/checkpoints': page_(checkpoints), '/system/audit/export': exportCfg,
    '/me/mfa': mfa, '/me/sessions': page_(sessions), '/me/login-history': page_(logins), '/me/passkeys': page_(passkeys), '/me/tokens': page_(tokens),
    '/subscriptions': page_(subs), '/subscriptions/s1/support-access': page_(grants), '/subscriptions/s1/members': page_(members),
  }
  await page.route(/\/api\/v1\/.*/, async (r) => {
    const req = r.request()
    const path = new URL(req.url()).pathname.replace('/api/v1', '')
    if (req.method() === 'GET') {
      if (path === '/security/findings/f1') return json(r, findings[0])
      if (path === '/security/quarantines/q1') return json(r, quarantine)
      if (routes[path]) return json(r, routes[path])
    }
    return r.fallback()
  })
}

export const shots = [
  { name: 'security-overview', url: '/security', role: 'operator' },
  { name: 'security-findings', url: '/security?tab=findings', role: 'operator' },
  { name: 'security-finding', url: '/security/findings/f1', role: 'operator' },
  { name: 'security-rules', url: '/security?tab=rules', role: 'operator' },
  { name: 'security-exceptions', url: '/security?tab=exceptions', role: 'operator' },
  { name: 'security-quarantines', url: '/security?tab=quarantines', role: 'operator' },
  { name: 'security-quarantine', url: '/security/quarantines/q1', role: 'operator' },
  { name: 'security-evidence', url: '/security?tab=evidence', role: 'operator' },
  { name: 'audit-events', url: '/system/audit', role: 'operator' },
  { name: 'audit-chain', url: '/system/audit?tab=chain', role: 'operator' },
  { name: 'audit-export', url: '/system/audit?tab=export', role: 'operator' },
  { name: 'account-signin', url: '/security', role: 'owner' },
  { name: 'account-devices', url: '/security?tab=devices', role: 'owner' },
  { name: 'account-team', url: '/security?tab=team', role: 'owner' },
  { name: 'account-tokens', url: '/security?tab=tokens', role: 'owner' },
  { name: 'account-support', url: '/security?tab=support', role: 'owner' },
  { name: 'account-report', url: '/security?tab=report', role: 'owner' },
]
