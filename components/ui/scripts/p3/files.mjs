// Screenshot mocks for Dateien / Editor / FTP-SFTP / Terminal. The dev API (main) may still answer 501 for these endpoints,
// so everything is mocked here (never in app code). Run with scripts/screens-p3.mjs: ONLY=files.
const now = Date.now()
const iso = (m = 0) => new Date(now + m * 60_000).toISOString()

const CAPS = ['files.read', 'files.write', 'ssh.read', 'ssh.manage', 'terminal.use', 'project.read', 'service.read', 'domain.read', 'backup.read', 'subscription.read', 'help.read', 'settings.read']
const ME = {
  operator: { capabilities: [...CAPS, 'system.read', 'service.env.read', 'service.deploy', 'service.logs'] },
  owner: { capabilities: [], memberships: [{ scope: 'customer', id: 'cust-1', name: 'Bäckerei Müller', role: 'owner', capabilities: CAPS.filter((c) => c !== 'settings.read') }] },
}

const entry = (name, type = 'file', size = 0, mode = '0644', ago = 120) => ({ name, type, size, mtime: iso(-ago), mode, owner: 'app' })
const TREE = {
  '/': [entry('public', 'dir', 4096, '0755', 300), entry('src', 'dir', 4096, '0755', 900), entry('storage', 'dir', 4096, '0775', 40), entry('.htaccess', 'file', 412, '0644', 2000), entry('.env', 'file', 280, '0600', 5000), entry('composer.json', 'file', 1204, '0644', 7000), entry('index.php', 'file', 2310, '0644', 60), entry('logo.png', 'file', 48210, '0644', 9000), entry('release.tar.gz', 'file', 18_420_000, '0644', 1500), entry('notizen.txt', 'file', 96, '0644', 20)],
  '/public': [entry('css', 'dir', 4096, '0755'), entry('index.html', 'file', 1820), entry('favicon.ico', 'file', 4286)],
}
const INDEX = `<?php
declare(strict_types=1);

// Einstiegspunkt der Anwendung
require __DIR__ . '/vendor/autoload.php';

use App\\Kernel;

$kernel = new Kernel($_ENV['APP_ENV'] ?? 'prod');
$response = $kernel->handle(Request::fromGlobals());

if ($response->getStatusCode() >= 500) {
    error_log('Fehler: ' . $response->getStatusCode());
}
$response->send();
`

const project = { id: 'p1', subscriptionId: 's1', name: 'webshop', slug: 'webshop', status: 'active' }
const env = { id: 'e1', projectId: 'p1', subscriptionId: 's1', kind: 'production', name: 'production', cellId: 'c-01', status: 'active', limits: { cpu: 2, memoryMB: 2048, diskGB: 20 }, usage: {}, permissions: CAPS, createdAt: iso(-9000) }
const service = { id: 'sv1', subscriptionId: 's1', projectId: 'p1', environmentId: 'e1', name: 'shop-app', kind: 'app', status: 'online', permissions: CAPS, createdAt: iso(-4000) }
const sshInfo = { enabled: true, host: 'ssh.panel.example', port: 2222, usernamePattern: '<benutzer>@<umgebungs-slug>', hostKeyFingerprints: ['SHA256:3k8mJ2xYb0QeJ6c1a9V0hP5fT2rLw7uD4nZsQ8pXyAo'], allowedKeyTypes: ['ed25519', 'ecdsa', 'rsa'], ftp: { status: 'off', host: null, port: null }, exampleCommand: 'sftp -P 2222 webmaster@webshop-produktion@ssh.panel.example' }
const sshUsers = [
  { id: 'u1', environmentId: 'e1', username: 'webmaster', publicKeys: [], passwordAuth: true, passwordSetAt: iso(-3000), shell: false, serviceId: null, enabled: true, status: 'active', lastLoginAt: iso(-90), createdAt: iso(-9000) },
  { id: 'u2', environmentId: 'e1', username: 'agentur', publicKeys: [{ publicKey: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:x', type: 'ed25519' }], passwordAuth: false, shell: true, serviceId: 'sv1', enabled: true, status: 'active', lastLoginAt: null, createdAt: iso(-4000) },
  { id: 'u3', environmentId: 'e1', username: 'altlast', publicKeys: [], passwordAuth: true, shell: false, serviceId: null, enabled: false, status: 'disabled', lastLoginAt: iso(-20000), createdAt: iso(-90000) },
]
const page = (items) => ({ items, total: items.length, page: 1, perPage: 100 })

export async function install(p, role = 'operator') {
  const json = (route, body, status = 200) => route.fulfill({ status, contentType: status >= 400 ? 'application/problem+json' : 'application/json', body: JSON.stringify(body) })
  await p.route('**/api/v1/**', async (route) => {
    const u = new URL(route.request().url())
    const path = u.pathname.replace('/api/v1', '')
    const m = route.request().method()
    if (path === '/me' && m === 'GET') {
      // Complete mock: the dev API may not be reachable or may know other accounts
      return json(route, { id: 'u1', email: 'demo@example.test', name: 'Demo', locale: 'de', security: { mfaEnabled: true, mfaRequired: false, passkeys: 1 }, memberships: [{ scope: 'platform', id: null, name: null, role: 'operator', capabilities: [] }], capabilities: [], ...ME[role] })
    }
    if (path === '/projects/p1') return json(route, project)
    if (path === '/environments/e1') return json(route, env)
    if (path === '/services/sv1') return json(route, service)
    if (path === '/services') return json(route, page([service]))
    if (path === '/environments/e1/files' && m === 'GET') {
      const dir = u.searchParams.get('path') || '/'
      return json(route, { path: dir, entries: TREE[dir] ?? [], truncated: false, ephemeral: u.searchParams.get('serviceId') === 'sv1', warningKey: u.searchParams.get('serviceId') ? 'files.ephemeral_warning' : null })
    }
    if (path === '/environments/e1/files/content' && m === 'GET') return json(route, { path: u.searchParams.get('path'), content: INDEX, encoding: 'utf-8', binary: false, size: INDEX.length, mtime: iso(-60), ephemeral: false })
    if (path === '/environments/e1/files/content' && m === 'PUT') {
      const body = route.request().postDataJSON()
      if (body.expectedMtime === 'stale') return json(route, { status: 409, code: 'files.conflict', title: 'Konflikt', params: { mtime: iso(-1) } }, 409)
      return json(route, { path: body.path, mtime: iso(0), size: body.content.length, snapshotId: 'snap1', backupId: 'b1', ephemeral: false })
    }
    if (path === '/environments/e1/ssh') return json(route, sshInfo)
    if (path === '/environments/e1/ssh-users' && m === 'GET') return json(route, page(role === 'owner' ? sshUsers.slice(0, 1) : sshUsers))
    if (path === '/system/settings') return json(route, { ssh: { allowPasswordAuth: true, passwordMinLength: 16, allowedKeyTypes: ['ed25519', 'ecdsa', 'rsa'] } })
    if (path === '/environments/e1/terminal-sessions' && m === 'POST') return json(route, { id: 't1', environmentId: 'e1', serviceId: null, wsUrl: 'wss://127.0.0.1:1/ws/terminal/x', expiresAt: iso(30), recording: false })
    if (path.startsWith('/environments/e1/') || path.startsWith('/environments/e1')) return json(route, { status: 501, code: 'not_implemented', title: 'Nicht implementiert' }, 501)
    return json(route, { items: [], total: 0, page: 1, perPage: 25, alerts: [], counts: {}, recentJobs: [] })
  })
}

const openFile = async (page) => { await page.getByRole('button', { name: 'index.php' }).click(); await page.waitForTimeout(2500) }

export const shots = [
  { name: 'dateien', path: '/environments/e1/files', as: 'operator', mobile: true, wait: 2000 },
  { name: 'auswahl', path: '/environments/e1/files', as: 'operator', act: async (page) => { await page.getByLabel('index.php auswählen').click(); await page.getByLabel('notizen.txt auswählen').click(); await page.getByLabel('logo.png auswählen').click() } },
  { name: 'editor', path: '/environments/e1/files', as: 'operator', mobile: true, act: openFile, wait: 2000 },
  { name: 'editor-gespeichert', path: '/environments/e1/files', as: 'operator', act: async (page) => { await openFile(page); await page.locator('.cm-content').click(); await page.keyboard.type('// Änderung\n'); await page.keyboard.press('Control+s'); await page.waitForTimeout(800) } },
  { name: 'editor-suche', path: '/environments/e1/files', as: 'operator', act: async (page) => { await openFile(page); await page.locator('.cm-content').click(); await page.keyboard.press('Control+f'); await page.keyboard.type('Kernel'); await page.waitForTimeout(500) } },
  { name: 'rechte', path: '/environments/e1/files', as: 'operator', act: async (page) => { await page.getByLabel('index.php auswählen').click(); await page.getByRole('button', { name: 'Rechte ändern' }).click(); await page.waitForTimeout(400) } },
  { name: 'verschieben', path: '/environments/e1/files', as: 'operator', act: async (page) => { await page.getByLabel('index.php auswählen').click(); await page.getByRole('button', { name: 'Verschieben' }).click(); await page.waitForTimeout(800) } },
  { name: 'service-dateien', path: '/services/sv1/files', as: 'operator', wait: 2000 },
  { name: 'sftp', path: '/environments/e1/sftp', as: 'operator', mobile: true, full: true, wait: 2000 },
  { name: 'sftp-neu', path: '/environments/e1/sftp', as: 'operator', act: async (page) => { await page.getByRole('button', { name: 'Neuer Zugang' }).first().click(); await page.waitForTimeout(500) } },
  { name: 'terminal', path: '/environments/e1/terminal', as: 'operator', mobile: true, wait: 1500 },
  { name: 'terminal-folgt', path: '/environments/e1/terminal', as: 'operator', act: async (page) => { await page.getByRole('button', { name: 'Terminal öffnen' }).click(); await page.waitForTimeout(10500) } },
  { name: 'dateien', path: '/environments/e1/files', as: 'owner', mobile: true, wait: 2000 },
  { name: 'sftp', path: '/environments/e1/sftp', as: 'owner', mobile: true, full: true, wait: 2000 },
]
