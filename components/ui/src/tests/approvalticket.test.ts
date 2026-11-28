import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.fn()
vi.mock('../api/client', () => ({ api: { POST: (...a: unknown[]) => post(...a), GET: vi.fn() } }))

import { setLocale } from '../i18n'
import { useApprovalStep } from '../composables/useApprovalStep'
import { useApproverRegistration } from '../composables/useApproverRegistration'
import type { ApprovalRequestState } from '../api/gate'

/** The approval page of nexusd only works from the panel: the link carries a single-use access ticket in its fragment (ADR-0017 addendum 2026-11-28). */
const ORIGIN = 'https://approve.example.test'
const TICKET = 'eyJ2IjoxfQ.c2lnbmF0dXJl'
const reply = (status: number, data?: unknown, error?: unknown) => ({ data, error, response: new Response(null, { status }) })
const options = { challenge: 'AAAA', rpId: 'panel.example.test', timeout: 300000, userVerification: 'required' as const, allowCredentials: [] }

function stubWindow(open: () => unknown) {
  const w = { PublicKeyCredential: class {}, location: { origin: 'https://panel.example.test' }, open: vi.fn(open), addEventListener: vi.fn(), removeEventListener: vi.fn() }
  vi.stubGlobal('window', w)
  vi.stubGlobal('navigator', { credentials: { get: vi.fn() } })
  return w
}

beforeAll(async () => { await setLocale('de') })
beforeEach(() => { post.mockReset() })
afterEach(() => { vi.unstubAllGlobals() })

describe('access ticket of the approval page', () => {
  it('the approval popup gets the link with the ticket in the FRAGMENT and nowhere in a query', async () => {
    const w = stubWindow(() => ({ close: vi.fn() }))
    post.mockResolvedValueOnce(reply(200, {
      optionsId: 'opt1', nonce: 'n1', expiresAt: '2026-11-28T12:00:00Z', digest: 'd', publicKey: options, approvalOrigin: ORIGIN,
      approvalUrl: `${ORIGIN}/approve#op=cell.purge&target=c-1&nonce=n1&notAfter=x&ticket=${TICKET}`,
    }))
    const s = useApprovalStep({ id: 1, op: 'cell.purge', target: { type: 'environment', id: 'e1' }, settle: vi.fn() } as unknown as ApprovalRequestState)
    await s.sign()
    const url = new URL((w.open.mock.calls[0] as unknown as [string])[0])
    expect(url.search).toBe('')
    expect(new URLSearchParams(url.hash.slice(1)).get('ticket')).toBe(TICKET)
    expect(url.hash).toContain('&return=')
  })

  it('"Freigabe-Passkey einrichten" opens the register link with its ticket in the fragment', async () => {
    const w = stubWindow(() => ({}))
    post.mockResolvedValueOnce(reply(200, { url: `${ORIGIN}/approve#register&ticket=${TICKET}`, origin: ORIGIN, expiresAt: '2026-11-28T12:00:00Z' }))
    const r = useApproverRegistration()
    expect(await r.start()).toBe(true)
    expect(post.mock.calls[0]![0]).toBe('/auth/approver-registration')
    const url = new URL((w.open.mock.calls[0] as unknown as [string])[0])
    expect(url.search).toBe('')
    expect(url.hash).toBe(`#register&ticket=${TICKET}`)
    expect(r.blocked.value).toBe(false)
  })

  it('a blocked popup keeps the link for a click; a refusal (not an administrator) shows the problem and opens nothing', async () => {
    const w = stubWindow(() => null)
    post.mockResolvedValueOnce(reply(200, { url: `${ORIGIN}/approve#register&ticket=${TICKET}`, origin: ORIGIN, expiresAt: 'x' }))
    const r = useApproverRegistration()
    expect(await r.start()).toBe(false)
    expect(r.blocked.value).toBe(true)
    expect(r.url.value).toContain('#register&ticket=')

    w.open.mockClear()
    post.mockResolvedValueOnce(reply(403, undefined, { type: 'about:blank', title: 'Forbidden', status: 403, code: 'auth.forbidden' }))
    const denied = useApproverRegistration()
    expect(await denied.start()).toBe(false)
    expect(denied.error.value).not.toBe('')
    expect(w.open).not.toHaveBeenCalled()
  })
})
