import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

// Minimal browser storage for the node test environment.
function memoryStorage(): Storage {
  const m = new Map<string, string>()
  return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => void m.set(k, String(v)), removeItem: (k) => void m.delete(k), clear: () => m.clear(), key: () => null, get length() { return m.size } }
}
vi.stubGlobal('localStorage', memoryStorage())
vi.stubGlobal('sessionStorage', memoryStorage())

const fetchMe = vi.fn(async () => {})
const push = vi.fn(async () => {})
vi.mock('../composables/useAuth', () => ({ useAuth: () => ({ fetchMe, clearSession: vi.fn() }) }))
vi.mock('@/router', () => ({ router: { push } }))

const { getToken, setToken } = await import('../api/client')
const imp = await import('../api/impersonation')
const { returnToOperator, enterCustomerPortal } = await import('../composables/useImpersonation')
const { i18n, setLocale } = await import('../i18n')
const Button = (await import('../components/ui/Button.vue')).default

const session = (over: Partial<import('../api/impersonation').ImpersonationSession> = {}): import('../api/impersonation').ImpersonationSession => ({
  id: 'imp1', token: 'imp-token', mode: 'view', expiresAt: new Date(Date.now() + 600_000).toISOString(), startedAt: new Date().toISOString(), reason: 'Ticket 4711: Domain',
  operator: { id: 'op', name: 'Olga' }, target: { userId: 'u1', name: 'Maria', email: 'm@example.org', customerId: 'c1', customerName: 'Bäckerei' }, ...over,
})

beforeEach(() => {
  imp.leaveImpersonation()
  setToken('operator-token')
  fetchMe.mockClear()
  push.mockClear()
})

describe('token swap', () => {
  it('uses the impersonation token as bearer and keeps the operator token apart', () => {
    imp.enterImpersonation(session(), '/customers/c1')
    expect(getToken()).toBe('imp-token')
    expect(sessionStorage.getItem('nexus.operator_token')).toBe('operator-token')
    expect(imp.isImpersonating.value).toBe(true)
    expect(imp.viewOnly.value).toBe(true)
  })

  it('restores the operator token and returns the page we came from', () => {
    imp.enterImpersonation(session(), '/customers/c1')
    expect(imp.leaveImpersonation()).toBe('/customers/c1')
    expect(getToken()).toBe('operator-token')
    expect(imp.isImpersonating.value).toBe(false)
    expect(sessionStorage.getItem('nexus.operator_token')).toBeNull()
  })

  it('never returns to an external address', () => {
    imp.enterImpersonation(session(), '//evil.example')
    expect(imp.leaveImpersonation()).toBe('/')
  })

  it('a second enter does not overwrite the stored operator token with the impersonation token', () => {
    imp.enterImpersonation(session(), '/')
    imp.enterImpersonation(session({ token: 'imp-2' }), '/')
    imp.leaveImpersonation()
    expect(getToken()).toBe('operator-token')
  })

  it('enterCustomerPortal reloads /me and opens the start page', async () => {
    await enterCustomerPortal(session(), '/customers/c1')
    expect(fetchMe).toHaveBeenCalledTimes(1)
    expect(push).toHaveBeenCalledWith('/')
  })
})

describe('countdown and auto-return', () => {
  it('counts down to zero and formats mm:ss', () => {
    const now = Date.parse('2026-01-01T10:00:00Z')
    expect(imp.secondsLeft('2026-01-01T10:01:05Z', now)).toBe(65)
    expect(imp.formatCountdown(65)).toBe('01:05')
    expect(imp.secondsLeft('2026-01-01T09:59:00Z', now)).toBe(0)
  })

  it('on expiry the operator is restored locally (no DELETE) and /me is reloaded', async () => {
    const calls: string[] = []
    vi.stubGlobal('fetch', vi.fn(async (r: Request) => { calls.push(r.method); return new Response(null, { status: 204 }) }))
    imp.enterImpersonation(session({ expiresAt: new Date(Date.now() - 1000).toISOString() }), '/customers/c1')
    await returnToOperator('expired')
    expect(calls).toEqual([])
    expect(getToken()).toBe('operator-token')
    expect(fetchMe).toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith('/customers/c1')
  })

  it('"Zurück zum Admin" ends the session on the server first, then restores the operator', async () => {
    const calls: string[] = []
    vi.stubGlobal('fetch', vi.fn(async (r: Request) => { calls.push(`${r.method} ${new URL(r.url, 'http://x').pathname}`); return new Response(null, { status: 204 }) }))
    imp.enterImpersonation(session(), '/subscriptions/s1')
    await returnToOperator('manual')
    expect(calls).toEqual(['DELETE /api/v1/impersonations/imp1'])
    expect(getToken()).toBe('operator-token')
    expect(push).toHaveBeenCalledWith('/subscriptions/s1')
  })
})

describe('view mode blocks writes', () => {
  beforeAll(async () => { await setLocale('de') })
  const render = (props: Record<string, unknown>) => renderToString(createSSRApp({ render: () => h(Button, props, () => 'Speichern') }).use(i18n))

  it('disables primary, danger and submit buttons with a tooltip, but not neutral or safe ones', async () => {
    imp.enterImpersonation(session({ mode: 'view' }), '/')
    const primary = await render({ variant: 'primary' })
    expect(primary).toContain('disabled')
    expect(primary).toContain('title="Im Ansichtsmodus nicht möglich"')
    expect(await render({ variant: 'danger' })).toContain('disabled')
    expect(await render({ variant: 'secondary', type: 'submit' })).toContain('disabled')
    expect(await render({ variant: 'secondary' })).not.toContain('disabled')
    expect(await render({ variant: 'primary', safe: true })).not.toContain('disabled')
    expect(await render({ variant: 'primary', to: '/x' })).not.toContain('disabled')
  })

  it('"Im Auftrag handeln" keeps writes enabled', async () => {
    imp.enterImpersonation(session({ mode: 'act' }), '/')
    expect(imp.viewOnly.value).toBe(false)
    expect(await render({ variant: 'primary' })).not.toContain('disabled')
  })
})
