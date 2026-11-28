import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const post = vi.fn()
vi.mock('../api/client', () => ({ api: { POST: (...a: unknown[]) => post(...a), GET: vi.fn() } }))

import { setLocale } from '../i18n'
import { PASSKEY_TIMEOUT_MS, getAssertion, passkeyErrorKind } from '../utils/webauthn'
import { usePasskeyStep } from '../composables/usePasskeyStep'
import { useApprovalStep } from '../composables/useApprovalStep'
import type { ApprovalRequestState } from '../api/gate'

const options = { challenge: 'AAAA', rpId: 'panel.example.test', timeout: 300000, userVerification: 'required' as const, allowCredentials: [{ type: 'public-key' as const, id: 'AQID' }] }
const cred = {
  id: 'AQID', rawId: new Uint8Array([1, 2, 3]).buffer, type: 'public-key', authenticatorAttachment: 'platform', getClientExtensionResults: () => ({}),
  response: { clientDataJSON: new Uint8Array([1]).buffer, authenticatorData: new Uint8Array([2]).buffer, signature: new Uint8Array([3]).buffer, userHandle: null },
}
const reply = (status: number, data?: unknown, error?: unknown) => ({ data, error, response: new Response(null, { status }) })
const challengeReply = { optionsId: 'opt1', nonce: 'n1', expiresAt: '2026-11-28T12:00:00Z', digest: 'd', publicKey: options, approvalUrl: null }

/** `get` that stays pending until its signal aborts (like a browser prompt nobody answers) */
function pendingGet() {
  return vi.fn((init: { signal: AbortSignal }) => new Promise((_, reject) => {
    init.signal.addEventListener('abort', () => reject(new DOMException('aborted', 'AbortError')))
  }))
}

beforeAll(async () => { await setLocale('de') })
beforeEach(() => { post.mockReset() })
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

describe('getAssertion', () => {
  it('asks with user verification, the allowed credentials and an abort signal, and converts the answer to base64url', async () => {
    const get = vi.fn(async (_init: unknown) => cred)
    vi.stubGlobal('navigator', { credentials: { get } })
    const out = await getAssertion(options)
    const init = get.mock.calls[0]![0] as { publicKey: Record<string, unknown>; signal: AbortSignal }
    expect(init.publicKey.userVerification).toBe('required')
    expect(init.publicKey.rpId).toBe('panel.example.test')
    expect((init.publicKey.allowCredentials as { id: Uint8Array }[])[0]!.id).toEqual(new Uint8Array([1, 2, 3]))
    expect(init.signal).toBeInstanceOf(AbortSignal)
    expect(out.response.signature).toBe('Aw')
  })

  it('stops waiting after 90 seconds with a TimeoutError', async () => {
    vi.useFakeTimers()
    vi.stubGlobal('navigator', { credentials: { get: pendingGet() } })
    const result = getAssertion(options).then(() => 'resolved', (e: DOMException) => e.name)
    await vi.advanceTimersByTimeAsync(PASSKEY_TIMEOUT_MS - 1)
    let settled = false
    void result.then(() => { settled = true })
    await Promise.resolve()
    expect(settled).toBe(false)
    await vi.advanceTimersByTimeAsync(2)
    expect(await result).toBe('TimeoutError')
  })

  it('aborts when the caller aborts (dialog closed)', async () => {
    vi.stubGlobal('navigator', { credentials: { get: pendingGet() } })
    const ctl = new AbortController()
    const result = getAssertion(options, { signal: ctl.signal }).catch((e: DOMException) => e.name)
    ctl.abort()
    expect(await result).toBe('AbortError')
  })

  it('names the failures the dialogs explain', () => {
    const kind = (name: string) => passkeyErrorKind(new DOMException('x', name))
    expect([kind('NotAllowedError'), kind('SecurityError'), kind('InvalidStateError'), kind('AbortError'), kind('TimeoutError'), kind('NotSupportedError'), kind('DataError')])
      .toEqual(['notAllowed', 'security', 'invalidState', 'aborted', 'timeout', 'unsupported', 'unknown'])
    expect(passkeyErrorKind(new Error('boom'))).toBe('unknown')
  })
})

describe('usePasskeyStep', () => {
  it('shows "waiting" while pending and a specific text per failure, and can be repeated', async () => {
    const step = usePasskeyStep()
    let release: (v: string) => void = () => {}
    const first = step.run(() => new Promise<string>((r) => { release = r }))
    expect(step.pending.value).toBe(true)
    release('ok')
    expect(await first).toBe('ok')
    expect(step.pending.value).toBe(false)
    expect(step.error.value).toBe('')

    const cases: [string, string][] = [
      ['NotAllowedError', 'Abgebrochen oder Zeitüberschreitung'],
      ['TimeoutError', '90 Sekunden'],
      ['SecurityError', 'falsche Domain'],
      ['InvalidStateError', 'nicht verwendet werden'],
    ]
    for (const [name, text] of cases) {
      expect(await step.run(async () => { throw new DOMException('x', name) })).toBeUndefined()
      expect(step.failed.value).toBe(true)
      expect(step.error.value).toContain(text)
    }
    // unknown errors show name and message
    await step.run(async () => { throw new TypeError('kaputt') })
    expect(step.error.value).toContain('TypeError: kaputt')
    // "try again" clears the error and works
    expect(await step.run(async () => 'second')).toBe('second')
    expect(step.failed.value).toBe(false)
    expect(step.error.value).toBe('')
  })

  it('stays silent when the dialog was closed (cancel)', async () => {
    const step = usePasskeyStep()
    const run = step.run((signal) => new Promise((_, reject) => signal.addEventListener('abort', () => reject(new DOMException('a', 'AbortError')))))
    step.cancel()
    expect(await run).toBeUndefined()
    expect(step.error.value).toBe('')
  })
})

describe('useApprovalStep (dialog logic)', () => {
  const request = (more: Partial<ApprovalRequestState> = {}) => {
    const settle = vi.fn()
    return { settle, req: { id: 1, op: 'cell.purge_now', target: { type: 'environment', id: 'e1' }, settle, ...more } as ApprovalRequestState }
  }
  const webauthn = (get: unknown) => {
    vi.stubGlobal('window', { PublicKeyCredential: class {} })
    vi.stubGlobal('navigator', { credentials: { get } })
  }

  it('one cell: challenge, passkey, assertion handed to the caller', async () => {
    webauthn(vi.fn(async () => cred))
    post.mockResolvedValueOnce(reply(200, challengeReply))
    const { req, settle } = request()
    const s = useApprovalStep(req)
    await s.sign()
    expect(post).toHaveBeenCalledWith('/auth/approval-challenge', { body: { op: 'cell.purge_now', target: { type: 'environment', id: 'e1' } } })
    expect(settle).toHaveBeenCalledTimes(1)
    expect(settle.mock.calls[0]![0]).toMatchObject({ optionsId: 'opt1', nonce: 'n1', credential: { id: 'AQID' } })
  })

  it('several cells: ONE challenge with all targets and ONE assertion', async () => {
    webauthn(vi.fn(async () => cred))
    post.mockResolvedValueOnce(reply(200, { ...challengeReply, targets: ['c-1', 'c-2', 'c-3'] }))
    const batch = [{ type: 'environment' as const, id: 'e1' }, { type: 'environment' as const, id: 'e2' }, { type: 'environment' as const, id: 'e3' }]
    const { req, settle } = request({ batch })
    await useApprovalStep(req).sign()
    expect(post).toHaveBeenCalledTimes(1)
    expect(post.mock.calls[0]![1].body).toEqual({ op: 'cell.purge_now', targets: batch })
    expect(settle).toHaveBeenCalledTimes(1)
    expect(settle.mock.calls[0]![0]).toMatchObject({ optionsId: 'opt1' })
  })

  it('falls back to one signature per cell when the server cannot do a batch', async () => {
    webauthn(vi.fn())
    for (const code of ['approval.batch_multi_node', 'approval.batch_unsupported']) {
      post.mockResolvedValueOnce(reply(422, undefined, { code, title: 'x', status: 422 }))
      const { req, settle } = request({ batch: [{ type: 'environment', id: 'e1' }, { type: 'environment', id: 'e2' }] })
      await useApprovalStep(req).sign()
      expect(settle).toHaveBeenCalledWith('unsupported')
    }
  })

  it('shows "waiting", then the reason and a retry; the retry signs again', async () => {
    const get = vi.fn()
    webauthn(get)
    let release: (e: unknown) => void = () => {}
    get.mockImplementationOnce(() => new Promise((_, reject) => { release = reject }))
    get.mockImplementationOnce(async () => cred)
    post.mockResolvedValue(reply(200, challengeReply))
    const { req, settle } = request()
    const s = useApprovalStep(req)
    const first = s.sign()
    await vi.waitFor(() => expect(s.waiting.value).toBe(true))
    expect(s.error.value).toBe('')
    release(new DOMException('denied', 'NotAllowedError'))
    await first
    expect(s.waiting.value).toBe(false)
    expect(s.error.value).toContain('Abgebrochen oder Zeitüberschreitung')
    expect(s.retry.value).toBe(true)
    expect(settle).not.toHaveBeenCalled()
    await s.sign() // "Erneut versuchen"
    expect(s.error.value).toBe('')
    expect(settle).toHaveBeenCalledTimes(1)
  })

  it('a server problem is shown as such; the approval page of nexusd still takes the paste route', async () => {
    webauthn(vi.fn())
    post.mockResolvedValueOnce(reply(409, undefined, { code: 'approval.node_unknown', title: 'Node unbekannt', status: 409 }))
    const a = useApprovalStep(request().req)
    await a.sign()
    expect(a.error.value).toBe('Node unbekannt')

    post.mockResolvedValueOnce(reply(200, { ...challengeReply, approvalUrl: 'https://approve.example.test/approve#x=1' }))
    const { req, settle } = request()
    const b = useApprovalStep(req)
    await b.sign()
    expect(b.page.value?.url).toContain('approve.example.test')
    expect(settle).not.toHaveBeenCalled()
  })

  it('closing the dialog stops the browser prompt and reports "dismissed"', async () => {
    const get = pendingGet()
    webauthn(get)
    post.mockResolvedValueOnce(reply(200, challengeReply))
    const { req, settle } = request()
    const s = useApprovalStep(req)
    const running = s.sign()
    await vi.waitFor(() => expect(get).toHaveBeenCalled())
    s.dismiss()
    await running
    expect(settle).toHaveBeenCalledWith(null)
    expect(s.error.value).toBe('')
  })
})

describe('useApprovalStep with the approval page of nexusd (popup, postMessage, fallback)', () => {
  const ORIGIN = 'https://approve.example.test'
  const envelope = { type: 'webauthn', credentialId: 'cid', clientDataJSON: 'Y2Q', authenticatorData: 'YWQ', signature: 'c2ln' }
  const pageReply = (more: Record<string, unknown> = {}) => reply(200, { ...challengeReply, approvalUrl: `${ORIGIN}/approve#op=cell.purge_now&target=c-1&nonce=n1&notAfter=x`, approvalOrigin: ORIGIN, ...more })

  /** a window with the parts the composable uses: open, location and a registry of message listeners */
  function fakeWindow(open: () => unknown) {
    const listeners = new Set<(e: unknown) => void>()
    const win = {
      PublicKeyCredential: class {}, location: { origin: 'https://panel.example.test' }, open: vi.fn(open),
      addEventListener: (type: string, fn: (e: unknown) => void) => { if (type === 'message') listeners.add(fn) },
      removeEventListener: (type: string, fn: (e: unknown) => void) => { if (type === 'message') listeners.delete(fn) },
    }
    vi.stubGlobal('window', win)
    vi.stubGlobal('navigator', { credentials: { get: vi.fn() } })
    return { win, listeners, send: (ev: { origin: string; source?: unknown; data: unknown }) => listeners.forEach((l) => l(ev)) }
  }
  const request = (more: Partial<ApprovalRequestState> = {}) => {
    const settle = vi.fn()
    return { settle, req: { id: 1, op: 'cell.purge_now', target: { type: 'environment', id: 'e1' }, settle, ...more } as ApprovalRequestState }
  }

  it('opens the page as popup (with the opener kept and the panel origin as return) and settles by itself on the message', async () => {
    const popup = { close: vi.fn() }
    const w = fakeWindow(() => popup)
    post.mockResolvedValueOnce(pageReply())
    const { req, settle } = request()
    const s = useApprovalStep(req)
    await s.sign()
    expect(w.win.open).toHaveBeenCalledTimes(1)
    const [url, , features] = w.win.open.mock.calls[0] as unknown as [string, string, string]
    expect(url).toContain(`${ORIGIN}/approve#`)
    expect(url).toContain('&return=' + encodeURIComponent('https://panel.example.test'))
    expect(features).not.toContain('noopener')
    expect(s.popupBlocked.value).toBe(false)

    w.send({ origin: ORIGIN, source: popup, data: { type: 'opennexus.approval', envelope: { ...envelope, nonce: 'EVIL', notAfter: 'EVIL' } } })
    expect(settle).toHaveBeenCalledTimes(1)
    // nonce and notAfter are those of OUR challenge, whatever the message says
    expect(settle.mock.calls[0]![0]).toEqual({ optionsId: 'opt1', nonce: 'n1', notAfter: '2026-11-28T12:00:00Z', envelope: { ...envelope, nonce: 'n1', notAfter: '2026-11-28T12:00:00Z' } })
    expect(popup.close).toHaveBeenCalled()
    expect(w.listeners.size).toBe(0)
    w.send({ origin: ORIGIN, source: popup, data: { type: 'opennexus.approval', envelope } }) // a second message does nothing
    expect(settle).toHaveBeenCalledTimes(1)
  })

  it('accepts messages only from the approval origin, from the opened window, with the exact shape', async () => {
    const popup = { close: vi.fn() }
    const w = fakeWindow(() => popup)
    post.mockResolvedValueOnce(pageReply())
    const { req, settle } = request()
    const s = useApprovalStep(req)
    await s.sign()
    const good = { type: 'opennexus.approval', envelope }
    w.send({ origin: 'https://evil.example', source: popup, data: good }) // foreign origin
    w.send({ origin: 'https://panel.example.test', source: popup, data: good }) // the panel's own origin is no approver
    w.send({ origin: ORIGIN + '.evil.example', source: popup, data: good })
    w.send({ origin: ORIGIN, source: {}, data: good }) // another window
    w.send({ origin: ORIGIN, source: popup, data: { type: 'other', envelope } })
    w.send({ origin: ORIGIN, source: popup, data: envelope }) // no wrapper
    w.send({ origin: ORIGIN, source: popup, data: 'text' })
    w.send({ origin: ORIGIN, source: popup, data: null })
    w.send({ origin: ORIGIN, source: popup, data: { type: 'opennexus.approval', envelope: { ...envelope, signature: '' } } }) // incomplete
    w.send({ origin: ORIGIN, source: popup, data: { type: 'opennexus.approval', envelope: { ...envelope, signature: 5 } } })
    expect(settle).not.toHaveBeenCalled()
    w.send({ origin: ORIGIN, source: popup, data: good })
    expect(settle).toHaveBeenCalledTimes(1)
  })

  it('a blocked popup shows the button state; the button opens the page and the message still settles', async () => {
    const popup = { close: vi.fn() }
    let allow = false
    const w = fakeWindow(() => (allow ? popup : null))
    post.mockResolvedValueOnce(pageReply())
    const { req, settle } = request()
    const s = useApprovalStep(req)
    await s.sign()
    expect(s.popupBlocked.value).toBe(true)
    expect(s.page.value?.origin).toBe(ORIGIN)
    allow = true
    expect(s.openPage()).toBe(true) // "Freigabeseite öffnen"
    expect(s.popupBlocked.value).toBe(false)
    w.send({ origin: ORIGIN, source: popup, data: { type: 'opennexus.approval', envelope } })
    expect(settle).toHaveBeenCalledTimes(1)
  })

  it('fallback: the pasted text still settles (and stops listening)', async () => {
    const w = fakeWindow(() => null)
    post.mockResolvedValueOnce(pageReply())
    const { req, settle } = request()
    const s = useApprovalStep(req)
    await s.sign()
    s.pasted.value = 'not json'
    s.submitEnvelope()
    expect(settle).not.toHaveBeenCalled()
    expect(s.error.value).toContain('keine gültige Freigabe')
    s.pasted.value = JSON.stringify(envelope)
    s.submitEnvelope()
    expect(settle).toHaveBeenCalledWith({ optionsId: 'opt1', nonce: 'n1', notAfter: '2026-11-28T12:00:00Z', envelope: { ...envelope, nonce: 'n1', notAfter: '2026-11-28T12:00:00Z' } })
    expect(w.listeners.size).toBe(0)
  })

  it('batch with the approval page: ONE challenge, one page, one settled assertion (no fallback to per cell)', async () => {
    const popup = { close: vi.fn() }
    const w = fakeWindow(() => popup)
    post.mockResolvedValueOnce(pageReply({ targets: ['c-1', 'c-2'], approvalUrl: `${ORIGIN}/approve#op=cell.purge_now&targets=c-1%2Cc-2&nonce=n1&notAfter=x` }))
    const batch = [{ type: 'environment' as const, id: 'e1' }, { type: 'environment' as const, id: 'e2' }]
    const { req, settle } = request({ batch })
    const s = useApprovalStep(req)
    await s.sign()
    expect(settle).not.toHaveBeenCalled()
    expect(post).toHaveBeenCalledTimes(1)
    w.send({ origin: ORIGIN, source: popup, data: { type: 'opennexus.approval', envelope } })
    expect(settle).toHaveBeenCalledTimes(1)
    expect(settle.mock.calls[0]![0]).toMatchObject({ optionsId: 'opt1', envelope: { credentialId: 'cid' } })
  })

  it('closing the dialog stops listening and closes the popup', async () => {
    const popup = { close: vi.fn() }
    const w = fakeWindow(() => popup)
    post.mockResolvedValueOnce(pageReply())
    const { req, settle } = request()
    const s = useApprovalStep(req)
    await s.sign()
    s.dismiss()
    expect(settle).toHaveBeenCalledWith(null)
    expect(popup.close).toHaveBeenCalled()
    expect(w.listeners.size).toBe(0)
  })
})
