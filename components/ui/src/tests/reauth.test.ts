import { beforeEach, describe, expect, it, vi } from 'vitest'
import { REAUTH_HEADER, isReauthRequired, withReauth } from '../api/client'
import { currentReauthToken, forgetReauthToken, reauthPrompt, requestReauth, storeReauthToken } from '../api/gate'
import { bytesToB64url, b64urlToBytes } from '../utils/webauthn'

const problem = (status: number, code: string) =>
  new Response(JSON.stringify({ status, code, title: code }), { status, headers: { 'Content-Type': 'application/problem+json' } })
const ok = () => new Response('{}', { status: 200 })
const req = () => new Request('http://localhost/api/v1/customers/1', { method: 'DELETE', body: JSON.stringify({ confirm: true }), headers: { 'Content-Type': 'application/json' } })

beforeEach(() => forgetReauthToken())

describe('reauth interceptor', () => {
  it('recognizes only the reauth problem', async () => {
    expect(await isReauthRequired(problem(403, 'auth.reauth_required'))).toBe(true)
    expect(await isReauthRequired(problem(403, 'auth.forbidden'))).toBe(false)
    expect(await isReauthRequired(problem(401, 'auth.reauth_required'))).toBe(false)
    expect(await isReauthRequired(ok())).toBe(false)
  })

  it('asks for confirmation on auth.reauth_required and retries once with X-Nexus-Reauth (body intact)', async () => {
    const seen: Request[] = []
    const base = vi.fn(async (r: Request) => { seen.push(r); return r.headers.has(REAUTH_HEADER) ? ok() : problem(403, 'auth.reauth_required') })
    const ask = vi.fn(async () => 'tok-1')
    const res = await withReauth(base, ask, () => null)(req())
    expect(res.status).toBe(200)
    expect(ask).toHaveBeenCalledTimes(1)
    expect(base).toHaveBeenCalledTimes(2)
    expect(seen[0].headers.has(REAUTH_HEADER)).toBe(false)
    expect(seen[1].headers.get(REAUTH_HEADER)).toBe('tok-1')
    expect(await seen[1].text()).toBe('{"confirm":true}')
  })

  it('returns the original problem when the dialog is dismissed and does not retry', async () => {
    const base = vi.fn(async () => problem(403, 'auth.reauth_required'))
    const res = await withReauth(base, async () => null, () => null)(req())
    expect(res.status).toBe(403)
    expect(base).toHaveBeenCalledTimes(1)
  })

  it('does not loop when the retry is rejected again', async () => {
    const base = vi.fn(async () => problem(403, 'auth.reauth_required'))
    const ask = vi.fn(async () => 'tok')
    const res = await withReauth(base, ask, () => null)(req())
    expect(res.status).toBe(403)
    expect(base).toHaveBeenCalledTimes(2)
    expect(ask).toHaveBeenCalledTimes(1)
  })

  it('sends a still valid token proactively so one confirmation covers following calls', async () => {
    const base = vi.fn(async (r: Request) => { expect(r.headers.get(REAUTH_HEADER)).toBe('valid'); return ok() })
    const ask = vi.fn(async () => 'never')
    await withReauth(base, ask, () => 'valid')(req())
    expect(ask).not.toHaveBeenCalled()
  })

  it('passes other errors through untouched', async () => {
    const base = vi.fn(async () => problem(403, 'auth.forbidden'))
    const ask = vi.fn(async () => 'x')
    expect((await withReauth(base, ask, () => null)(req())).status).toBe(403)
    expect(ask).not.toHaveBeenCalled()
  })
})

describe('reauth gate', () => {
  it('caches the token until shortly before it expires', () => {
    storeReauthToken('abc', new Date(Date.now() + 60_000).toISOString())
    expect(currentReauthToken()).toBe('abc')
    storeReauthToken('old', new Date(Date.now() + 1_000).toISOString())
    expect(currentReauthToken()).toBeNull()
  })

  it('shares one dialog between concurrent callers and settles them together', async () => {
    const a = requestReauth()
    const b = requestReauth()
    expect(reauthPrompt.value).not.toBeNull()
    reauthPrompt.value?.settle('t')
    expect(await a).toBe('t')
    expect(await b).toBe('t')
    expect(reauthPrompt.value).toBeNull()
  })
})

describe('webauthn base64url helpers', () => {
  it('round-trips bytes without padding', () => {
    const bytes = new Uint8Array([251, 255, 0, 1, 2, 250])
    const text = bytesToB64url(bytes)
    expect(text).not.toMatch(/[+/=]/)
    expect([...b64urlToBytes(text)]).toEqual([...bytes])
  })
})
