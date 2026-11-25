import { beforeEach, describe, expect, it } from 'vitest'
import { canOpenDbAdmin, clearSession, isSessionActive, loadSession, safeDbAdminUrl, saveSession, toolForEngine } from '../utils/dbadmin'

const token = 'A'.repeat(43)

describe('database administration in the browser', () => {
  it('picks the tool by engine: phpMyAdmin for MariaDB/MySQL, Adminer for PostgreSQL', () => {
    expect(toolForEngine('mariadb')).toBe('phpmyadmin')
    expect(toolForEngine('mysql')).toBe('phpmyadmin')
    expect(toolForEngine('postgres')).toBe('adminer')
    expect(toolForEngine('oracle')).toBeNull()
    expect(toolForEngine(undefined)).toBeNull()
  })

  it('offers the button only for a running database, an engine with a tool and a person who may use it', () => {
    const ok = { kind: 'database', status: 'online', engine: 'mariadb', allowed: true }
    expect(canOpenDbAdmin(ok)).toBe(true)
    expect(canOpenDbAdmin({ ...ok, allowed: false })).toBe(false)
    expect(canOpenDbAdmin({ ...ok, status: 'stopped' })).toBe(false)
    expect(canOpenDbAdmin({ ...ok, kind: 'website' })).toBe(false)
    expect(canOpenDbAdmin({ ...ok, engine: 'oracle' })).toBe(false)
  })

  it('opens only addresses of the edge below /dbadmin/', () => {
    expect(safeDbAdminUrl(`/dbadmin/${token}/`)).toBe(`/dbadmin/${token}/`)
    expect(safeDbAdminUrl(`https://misty-puffin-733d.pipercode.dev/dbadmin/${token}/`)).toBe(`https://misty-puffin-733d.pipercode.dev/dbadmin/${token}/`)
    for (const bad of ['http://site.example/dbadmin/' + token + '/', 'https://u:p@site.example/dbadmin/' + token + '/', 'https://site.example:8443/dbadmin/' + token + '/', 'https://site.example/x/dbadmin/' + token + '/', '//evil.example/', 'javascript:alert(1)', '/dbadmin/x/', `/dbadmin/${token}/../../x`, '', null, undefined]) {
      expect(safeDbAdminUrl(bad as string)).toBeNull()
    }
  })

  it('knows whether a session is still active', () => {
    const now = Date.parse('2026-01-01T10:00:00Z')
    expect(isSessionActive({ expiresAt: '2026-01-01T10:30:00Z' }, now)).toBe(true)
    expect(isSessionActive({ expiresAt: '2026-01-01T09:59:59Z' }, now)).toBe(false)
    expect(isSessionActive({ expiresAt: 'garbage' }, now)).toBe(false)
    expect(isSessionActive(null, now)).toBe(false)
  })
})

describe('remembered session', () => {
  const store = new Map<string, string>()
  beforeEach(() => {
    store.clear()
    ;(globalThis as { sessionStorage?: unknown }).sessionStorage = {
      getItem: (k: string) => store.get(k) ?? null, setItem: (k: string, v: string) => void store.set(k, v), removeItem: (k: string) => void store.delete(k),
    }
  })
  const session = (expiresAt: string) => ({ tool: 'phpmyadmin' as const, url: `/dbadmin/${token}/`, expiresAt, readOnly: false })

  it('returns an active session, forgets an expired one and survives broken storage', () => {
    const now = Date.parse('2026-01-01T10:00:00Z')
    saveSession('S1', session('2026-01-01T11:00:00Z'))
    expect(loadSession('S1', now)?.url).toBe(`/dbadmin/${token}/`)
    saveSession('S2', session('2026-01-01T09:00:00Z'))
    expect(loadSession('S2', now)).toBeNull()
    expect(store.has('nexus.dbadmin.S2')).toBe(false)
    store.set('nexus.dbadmin.S3', '{not json')
    expect(loadSession('S3', now)).toBeNull()
    clearSession('S1')
    expect(loadSession('S1', now)).toBeNull()
    ;(globalThis as { sessionStorage?: unknown }).sessionStorage = undefined
    expect(loadSession('S1', now)).toBeNull()
  })
})
