import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  baseName, bitsToMode, breadcrumbs, classifySaveError, classifyUpload, deleteNeedsPlan, editability, fileKind, filterEntries, isExtractable, isValidMode, isValidName,
  joinPath, languageFor, modeToBits, normalizePath, parentPath, pruneSelection, rangeSelection, sortEntries, TEXT_UPLOAD_LIMIT, toggleAll, toggleSelection, type FileEntry,
} from '../views/files/filePath'
import { filesApi } from '../views/files/filesApi'
import { ApiError } from '../composables/useApi'
import {
  DEFAULT_SFTP_SETTINGS, buildSftpPayload, emptySftpForm, gatewayUser, keyProblem, sftpCommand, slugFromExample, validateSftp, type SftpForm,
} from '../views/sftp/sftpPayload'
import { encodeInput, encodePing, encodeResize, formatRemaining, parseControl, phaseAfterSocketEnd, resolveWsUrl } from '../views/terminal/protocol'
import { CONTEXTS, visibleSections, type ContextType } from '../navContext'

const entry = (name: string, type: FileEntry['type'] = 'file', size = 10, mtime = '2026-01-01T10:00:00Z', mode = '0644'): FileEntry => ({ name, type, size, mtime, mode, owner: 'app' })

afterEach(() => vi.unstubAllGlobals())

/** The real client builds relative URLs (`/api/v1/...`), which need an origin in node: same client, absolute base. */
vi.mock('../api/client', async () => {
  const { default: createClient } = await import('openapi-fetch')
  return { api: createClient({ baseUrl: 'http://localhost/api/v1', fetch: (r: Request) => globalThis.fetch(r) }) }
})
function stubFetch(handler: (r: Request) => Promise<Response>) {
  // the API client calls fetch(Request); the relay upload calls fetch(url, init)
  vi.stubGlobal('fetch', vi.fn((input: Request | string, init?: RequestInit) => handler(input instanceof Request ? input : new Request(input, init))))
}

describe('file paths and breadcrumbs', () => {
  it('normalizes and never leaves the root', () => {
    expect(normalizePath('')).toBe('/')
    expect(normalizePath('a//b/./c/')).toBe('/a/b/c')
    expect(normalizePath('/a/../../etc')).toBe('/etc')
    expect(normalizePath('../..')).toBe('/')
    expect(joinPath('/www', 'index.php')).toBe('/www/index.php')
    expect(parentPath('/www/css/site.css')).toBe('/www/css')
    expect(parentPath('/www')).toBe('/')
    expect(baseName('/www/css/site.css')).toBe('site.css')
  })

  it('breadcrumbs: every crumb leads to its full path, the first is the root', () => {
    expect(breadcrumbs('/')).toEqual([{ name: '', path: '/', root: true }])
    expect(breadcrumbs('/www/css')).toEqual([
      { name: '', path: '/', root: true },
      { name: 'www', path: '/www', root: false },
      { name: 'css', path: '/www/css', root: false },
    ])
  })

  it('validates names', () => {
    for (const bad of ['', ' ', '.', '..', 'a/b', 'a\\b', 'a\u0007b']) expect(isValidName(bad)).toBe(false)
    for (const good of ['.htaccess', 'index.php', 'Mein Ordner']) expect(isValidName(good)).toBe(true)
  })
})

describe('sorting, filtering, selection', () => {
  const list = [entry('b.txt', 'file', 5), entry('Zeta', 'dir'), entry('a10.txt', 'file', 50), entry('a2.txt', 'file', 1), entry('alpha', 'dir')]

  it('folders first, names natural and case-insensitive', () => {
    expect(sortEntries(list, 'name', 'asc').map((e) => e.name)).toEqual(['alpha', 'Zeta', 'a2.txt', 'a10.txt', 'b.txt'])
    expect(sortEntries(list, 'name', 'desc').map((e) => e.name)).toEqual(['Zeta', 'alpha', 'b.txt', 'a10.txt', 'a2.txt'])
    expect(sortEntries(list, 'size', 'desc').filter((e) => e.type === 'file').map((e) => e.name)).toEqual(['a10.txt', 'b.txt', 'a2.txt'])
  })

  it('filters by name part', () => {
    expect(filterEntries(list, 'TXT').map((e) => e.name)).toEqual(['b.txt', 'a10.txt', 'a2.txt'])
    expect(filterEntries(list, '  ')).toHaveLength(5)
  })

  it('selection: toggle, shift range in either direction, select all, prune after reload', () => {
    const order = ['a', 'b', 'c', 'd', 'e']
    expect([...toggleSelection(new Set(['a']), 'b')]).toEqual(['a', 'b'])
    expect([...toggleSelection(new Set(['a', 'b']), 'a')]).toEqual(['b'])
    expect([...rangeSelection(order, 'b', 'd')]).toEqual(['b', 'c', 'd'])
    expect([...rangeSelection(order, 'd', 'b')]).toEqual(['b', 'c', 'd'])
    expect([...rangeSelection(order, null, 'c')]).toEqual(['c'])
    expect([...toggleAll(order, new Set())]).toEqual(order)
    expect(toggleAll(order, new Set(order)).size).toBe(0)
    expect([...pruneSelection(new Set(['a', 'x']), order)]).toEqual(['a'])
  })

  it('delete needs a plan for folders and for several paths, a single file does not', () => {
    expect(deleteNeedsPlan([entry('a')])).toBe(false)
    expect(deleteNeedsPlan([entry('a'), entry('b')])).toBe(true)
    expect(deleteNeedsPlan([entry('d', 'dir')])).toBe(true)
  })
})

describe('permissions, kinds, languages', () => {
  it('checkboxes and number stay in sync', () => {
    expect(bitsToMode(modeToBits('0644'))).toBe('0644')
    expect(bitsToMode(modeToBits('755'))).toBe('0755')
    expect(modeToBits('0640').group).toEqual({ r: true, w: false, x: false })
    expect(modeToBits('4755').owner).toEqual({ r: false, w: false, x: false }) // setuid is never offered
    expect(isValidMode('0644')).toBe(true)
    expect(isValidMode('4755')).toBe(false)
    expect(isValidMode('8')).toBe(false)
  })

  it('kinds and editor languages', () => {
    expect(fileKind(entry('x', 'dir'))).toBe('folder')
    expect(fileKind(entry('logo.png'))).toBe('image')
    expect(fileKind(entry('site.tar.gz'))).toBe('archive')
    expect(fileKind(entry('index.php'))).toBe('code')
    expect(isExtractable('a.zip')).toBe(true)
    expect(isExtractable('a.txt')).toBe(false)
    const cases: Record<string, string> = {
      'index.php': 'php', 'app.js': 'javascript', 'main.ts': 'typescript', 'a.css': 'css', 'a.html': 'html', 'a.json': 'json', 'a.yml': 'yaml', 'README.md': 'markdown',
      '.htaccess': 'apache', 'php.ini': 'ini', '.env': 'ini', 'dump.sql': 'sql', 'deploy.sh': 'shell', 'notes.txt': 'plain',
    }
    for (const [name, lang] of Object.entries(cases)) expect(languageFor(name), name).toBe(lang)
  })

  it('read-only for binary and too large files', () => {
    expect(editability(entry('a.php', 'file', 2048), 1024)).toBe('ok')
    expect(editability(entry('a.php', 'file', 2 * 1024 * 1024), 1024)).toBe('too_large')
    expect(editability(entry('photo.jpg'), 1024)).toBe('binary')
    expect(editability(entry('logo.svg'), 1024)).toBe('ok')
    expect(editability(entry('d', 'dir'), 1024)).toBe('not_file')
  })
})

describe('upload routing (text up to 5 MiB until the binary relay exists)', () => {
  const enc = (s: string) => new TextEncoder().encode(s)
  it('text goes through the content endpoint, binary and oversized do not', () => {
    expect(TEXT_UPLOAD_LIMIT).toBe(5 * 1024 * 1024)
    expect(classifyUpload({ name: 'a.php', size: 5 }, enc('<?php'))).toBe('text')
    expect(classifyUpload({ name: 'a.bin', size: 3 }, new Uint8Array([0xff, 0xfe, 0x00]))).toBe('binary')
    expect(classifyUpload({ name: 'a.txt', size: 3 }, new Uint8Array([0x61, 0x00, 0x62]))).toBe('binary')
    expect(classifyUpload({ name: 'big.txt', size: TEXT_UPLOAD_LIMIT + 1 }, enc('x'))).toBe('too_large')
    expect(classifyUpload({ name: 'photo.jpg', size: 100, type: 'image/jpeg' })).toBe('binary')
    expect(classifyUpload({ name: 'a.json', size: 100, type: 'application/json' })).toBe('text')
  })
})

describe('saving with expectedMtime: 409 handling', () => {
  const problem = (status: number, code: string, params?: object) =>
    new Response(JSON.stringify({ status, code, title: code, params }), { status, headers: { 'Content-Type': 'application/problem+json' } })

  it('classifies the file error codes', () => {
    expect(classifySaveError('files.conflict')).toBe('conflict')
    expect(classifySaveError('files.exists')).toBe('exists')
    expect(classifySaveError('files.too_large')).toBe('too_large')
    expect(classifySaveError('files.path_denied')).toBe('denied')
    expect(classifySaveError(undefined)).toBe('other')
  })

  it('a stale mtime is a conflict; the overwrite retry sends the current mtime', async () => {
    const bodies: Record<string, unknown>[] = []
    let n = 0
    stubFetch(async (r: Request) => {
      bodies.push((await r.json()) as Record<string, unknown>)
      return n++ === 0 ? problem(409, 'files.conflict', { mtime: '2026-02-02T00:00:00Z' }) : new Response(JSON.stringify({ path: '/a.php', mtime: '2026-02-03T00:00:00Z', size: 3, snapshotId: 'snap1', backupId: 'b1', ephemeral: false }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    })
    const scope = { environmentId: 'e1', serviceId: 's1' }
    const err = await filesApi.save(scope, '/a.php', 'abc', '2026-01-01T00:00:00Z').catch((e: unknown) => e)
    expect(err).toBeInstanceOf(ApiError)
    expect(classifySaveError((err as ApiError).problem.code)).toBe('conflict')
    expect(bodies[0]).toMatchObject({ path: '/a.php', content: 'abc', expectedMtime: '2026-01-01T00:00:00Z', serviceId: 's1' })

    const saved = await filesApi.save(scope, '/a.php', 'abc', (err as ApiError).problem.params?.mtime as string)
    expect(bodies[1].expectedMtime).toBe('2026-02-02T00:00:00Z')
    expect(saved.snapshotId).toBe('snap1') // "Gespeichert - Stand davor wiederherstellen"
  })

  it('a new file is saved with expectedMtime null', async () => {
    let body: Record<string, unknown> = {}
    stubFetch(async (r: Request) => { body = (await r.json()) as Record<string, unknown>; return new Response('{"path":"/n","mtime":"2026-01-01T00:00:00Z","size":0,"snapshotId":null,"ephemeral":false}', { status: 200, headers: { 'Content-Type': 'application/json' } }) })
    await filesApi.save({ environmentId: 'e1' }, '/n.txt', '', null)
    expect(body.expectedMtime).toBeNull()
    expect(body.serviceId).toBeNull()
  })

  it('binary upload: link from the control plane, then the raw file to the relay', async () => {
    const sent: { url: string; method: string; type: string | null; body: unknown }[] = []
    stubFetch(async (r: Request) => {
      sent.push({ url: r.url, method: r.method, type: r.headers.get('Content-Type'), body: r.url.endsWith('/upload-link') ? await r.json() : r.body ? 'raw' : null })
      if (r.url.endsWith('/upload-link')) return new Response(JSON.stringify({ url: 'http://localhost/stream/upload/tok', method: 'POST', expiresAt: '2026-01-01T00:01:00Z', maxBytes: 104857600 }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      return new Response('{"ok":true,"result":{"size":3}}', { status: 200, headers: { 'Content-Type': 'application/json' } })
    })
    const file = new File([new Uint8Array([0, 1, 2])], 'logo.png', { type: 'image/png' })
    await filesApi.uploadBinary({ environmentId: 'e1', serviceId: 's1' }, '/img', file, false)
    expect(sent[0].url).toContain('/environments/e1/files/upload-link')
    expect(sent[0].body).toMatchObject({ path: '/img', name: 'logo.png', overwrite: false, sizeBytes: 3, serviceId: 's1' })
    expect(sent[1]).toMatchObject({ url: 'http://localhost/stream/upload/tok', method: 'POST', type: 'application/octet-stream' })
  })

  it('without a relay the multipart endpoint is the fallback; a relay refusal becomes an ApiError with its code', async () => {
    const urls: string[] = []
    stubFetch(async (r: Request) => {
      urls.push(r.url)
      return r.url.endsWith('/upload-link') ? problem(409, 'files.stream_unavailable') : new Response('{"path":"/a","mtime":"2026-01-01T00:00:00Z","size":1,"snapshotId":null,"ephemeral":false}', { status: 200, headers: { 'Content-Type': 'application/json' } })
    })
    await filesApi.uploadBinary({ environmentId: 'e1' }, '/', new File(['x'], 'a.txt'), false)
    expect(urls.map((u) => u.split('/files/')[1])).toEqual(['upload-link', 'upload'])

    stubFetch(async (r: Request) => r.url.endsWith('/upload-link')
      ? new Response(JSON.stringify({ url: 'http://localhost/stream/upload/t', method: 'POST', expiresAt: 'x', maxBytes: 1 }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      : new Response('{"ok":false,"error":{"code":"files.too_large"}}', { status: 413 }))
    const err = await filesApi.uploadBinary({ environmentId: 'e1' }, '/', new File(['xx'], 'a.bin'), false).catch((e: unknown) => e)
    expect(err).toBeInstanceOf(ApiError)
    expect([(err as ApiError).problem.status, (err as ApiError).problem.code]).toEqual([413, 'files.too_large'])
  })

  it('delete of folders asks for a plan first (confirm false), then confirms', async () => {
    const sent: Record<string, unknown>[] = []
    stubFetch(async (r: Request) => { sent.push((await r.json()) as Record<string, unknown>); return new Response('{"action":"files.delete","steps":[]}', { status: 200, headers: { 'Content-Type': 'application/json' } }) })
    const request = filesApi.opRequest({ environmentId: 'e1' }, { op: 'delete', paths: ['/old'], recursive: true })
    await request(false)
    await request(true)
    expect(sent.map((b) => b.confirm)).toEqual([false, true])
    expect(sent[0]).toMatchObject({ op: 'delete', paths: ['/old'], recursive: true })
  })
})

describe('SFTP access payload', () => {
  const form = (patch: Partial<SftpForm>): SftpForm => ({ ...emptySftpForm(), username: 'webmaster', ...patch })
  const KEY = `ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIEXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLEEXAMPLE me`
  const s = DEFAULT_SFTP_SETTINGS

  it('default: password generated by the server, SFTP only, whole environment', () => {
    expect(validateSftp(form({}), s)).toEqual({})
    expect(buildSftpPayload(form({}), s)).toEqual({ username: 'webmaster', shell: false, passwordAuth: true, serviceId: null })
  })

  it('own password: sent as password, at least the configured minimum length', () => {
    expect(validateSftp(form({ passwordMode: 'own', password: 'short' }), s).password).toBe('sftp.err.password_short')
    const long = 'a-very-long-passphrase-123'
    expect(validateSftp(form({ passwordMode: 'own', password: long }), s)).toEqual({})
    expect(buildSftpPayload(form({ passwordMode: 'own', password: long }), s)).toMatchObject({ passwordAuth: true, password: long })
    expect(validateSftp(form({ passwordMode: 'own', password: 'x'.repeat(20) }), { ...s, passwordMinLength: 24 }).password).toBeDefined()
  })

  it('key only: no passwordAuth, no password, one public key', () => {
    const p = buildSftpPayload(form({ usePassword: false, useKey: true, publicKey: ` ${KEY} ` }), s)
    expect(p.passwordAuth).toBe(false)
    expect(p.password).toBeUndefined()
    expect(p.publicKeys).toEqual([{ publicKey: KEY }])
  })

  it('password and key together are both sent', () => {
    const p = buildSftpPayload(form({ useKey: true, publicKey: KEY }), s)
    expect(p.passwordAuth).toBe(true)
    expect(p.publicKeys).toHaveLength(1)
  })

  it('needs password or key; when the operator disallows passwords only a key counts', () => {
    expect(validateSftp(form({ usePassword: false, useKey: false }), s).auth).toBe('sftp.err.auth_required')
    const off = { ...s, allowPasswordAuth: false }
    expect(validateSftp(form({ usePassword: true }), off).auth).toBe('sftp.err.auth_required')
    expect(buildSftpPayload(form({ usePassword: true, useKey: true, publicKey: KEY }), off).passwordAuth).toBe(false)
  })

  it('validates user names, key prefixes, private keys and the operator key types', () => {
    for (const bad of ['', 'ab', 'Webmaster', '1abc', 'a'.repeat(33), 'we bm']) expect(validateSftp(form({ username: bad }), s).username, bad).toBeDefined()
    expect(keyProblem('', s.allowedKeyTypes)).toBe('empty')
    expect(keyProblem('hello world', s.allowedKeyTypes)).toBe('prefix')
    expect(keyProblem('ssh-ed25519 short', s.allowedKeyTypes)).toBe('format')
    expect(keyProblem('-----BEGIN OPENSSH PRIVATE KEY-----', s.allowedKeyTypes)).toBe('private_key')
    expect(keyProblem(KEY, ['rsa'])).toBe('type_not_allowed')
    expect(keyProblem(KEY, s.allowedKeyTypes)).toBeNull()
  })

  it('shell access and service root', () => {
    expect(buildSftpPayload(form({ access: 'ssh', serviceId: 'svc1' }), s)).toMatchObject({ shell: true, serviceId: 'svc1' })
  })

  it('connection card values: login name and sftp command', () => {
    const slug = slugFromExample('sftp -P 2222 deploy@mein-projekt-produktion@ssh.panel.example')
    expect(slug).toBe('mein-projekt-produktion')
    const login = gatewayUser('<benutzer>@<umgebungs-slug>', 'webmaster', slug!)
    expect(login).toBe('webmaster@mein-projekt-produktion')
    expect(sftpCommand(2222, login, 'ssh.panel.example')).toBe('sftp -P 2222 webmaster@mein-projekt-produktion@ssh.panel.example')
    expect(slugFromExample(undefined)).toBeNull()
  })
})

describe('terminal protocol framing', () => {
  it('client control messages: resize (clamped to the API limits) and ping', () => {
    expect(JSON.parse(encodeResize(120, 30))).toEqual({ type: 'resize', cols: 120, rows: 30 })
    expect(JSON.parse(encodeResize(5, 1000))).toEqual({ type: 'resize', cols: 20, rows: 200 })
    expect(JSON.parse(encodeResize(Number.NaN, 30)).cols).toBe(20)
    expect(JSON.parse(encodePing())).toEqual({ type: 'ping' })
  })

  it('keyboard input is a binary UTF-8 frame', () => {
    const f = encodeInput('ä\r')
    expect(f).toBeInstanceOf(Uint8Array)
    expect([...f]).toEqual([0xc3, 0xa4, 0x0d])
  })

  it('server control messages: pong, warning, closed; everything else is ignored', () => {
    expect(parseControl('{"type":"pong"}')).toEqual({ type: 'pong' })
    expect(parseControl('{"type":"warning","key":"terminal.idle_warning","params":{"seconds":60}}')).toEqual({ type: 'warning', key: 'terminal.idle_warning', params: { seconds: 60 } })
    expect(parseControl('{"type":"closed","reason":"idle"}')).toEqual({ type: 'closed', reason: 'idle' })
    expect(parseControl('{"type":"closed","reason":"???"}')).toEqual({ type: 'closed', reason: 'policy' })
    expect(parseControl('not json')).toBeNull()
    expect(parseControl('{"type":"evil"}')).toBeNull()
    expect(parseControl('null')).toBeNull()
  })

  it('socket URL: wss only (ws for local http), relative URLs resolve against the page', () => {
    const https = { protocol: 'https:', host: 'panel.example' }
    expect(resolveWsUrl('wss://panel.example/ws/terminal/tok', https)).toBe('wss://panel.example/ws/terminal/tok')
    expect(resolveWsUrl('/ws/terminal/tok', https)).toBe('wss://panel.example/ws/terminal/tok')
    expect(resolveWsUrl('/ws/terminal/tok', { protocol: 'http:', host: '127.0.0.1:5188' })).toBe('ws://127.0.0.1:5188/ws/terminal/tok')
    expect(resolveWsUrl('javascript:alert(1)', https)).toBeNull()
  })

  it('timer and end of socket: a socket that never opened is "unavailable" (calm state), an ended session is "closed"', () => {
    expect(formatRemaining(125_000)).toBe('02:05')
    expect(formatRemaining(-5)).toBe('00:00')
    expect(phaseAfterSocketEnd(false, false)).toBe('unavailable')
    expect(phaseAfterSocketEnd(true, false)).toBe('closed')
    expect(phaseAfterSocketEnd(false, true)).toBe('closed')
  })
})

describe('contextual sidebar sections for Umgebung and Service', () => {
  const owner = ['service.read', 'domain.read', 'backup.read', 'files.read', 'files.write', 'ssh.read', 'ssh.manage', 'terminal.use']
  const can = (caps: string[]) => (...needed: string[]) => needed.some((n) => caps.includes(n))
  const ids = (t: ContextType, caps: string[], simple: boolean) => visibleSections(t, { can: can(caps), simple }).map((s) => s.id)

  it('Umgebung: Dateien, FTP/SFTP and Terminal', () => {
    expect(ids('environment', owner, false)).toEqual(['overview', 'services', 'domains', 'backups', 'files', 'sftp', 'terminal', 'egress'])
  })
  it('Service: Dateien and Terminal (no SFTP section: the access belongs to the environment)', () => {
    const s = ids('service', [...owner, 'service.deploy', 'service.logs', 'service.env.read'], false)
    expect(s).toContain('files')
    expect(s).toContain('terminal')
    expect(s).not.toContain('sftp')
  })
  it('simple customer view: Dateien and FTP-Zugang yes, Terminal hidden', () => {
    expect(ids('environment', owner, true)).toEqual(['overview', 'services', 'domains', 'backups', 'files', 'sftp'])
    expect(ids('service', owner, true)).toEqual(['overview', 'domains', 'files', 'settings'])
  })
  it('sections follow the capabilities', () => {
    expect(ids('environment', ['files.read'], false)).toEqual(['overview', 'files', 'egress'])
    expect(ids('environment', [], false)).not.toContain('files')
  })
  it('every new section is a path below the object', () => {
    for (const t of ['environment', 'service'] as const) expect(CONTEXTS[t].sections.some((s) => s.id === 'files')).toBe(true)
  })
})
