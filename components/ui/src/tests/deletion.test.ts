import { beforeEach, describe, expect, it, vi } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { addReason, withReason } from '../api/deletionReason'
import { isPasskeyRequired, withReauth, REAUTH_HEADER } from '../api/client'
import { currentReauthToken, forgetReauthToken, reauthPrompt, requestReauth, storeReauthToken } from '../api/gate'
import { HUB } from '../settings/registry'

const problem = (status: number, code: string) =>
  new Response(JSON.stringify({ status, code, title: code }), { status, headers: { 'Content-Type': 'application/problem+json' } })
const post = (body: unknown, method = 'POST') => new Request('http://localhost/api/v1/services/1', { method, body: JSON.stringify(body), headers: { 'Content-Type': 'application/json' } })

beforeEach(() => forgetReauthToken())

describe('the reason of an operator travels with the confirming call (deletion policy)', () => {
  it('adds the reason to the body of a confirming request while the dialog executes, and only then', async () => {
    const plain = await addReason(post({ confirm: true }))
    expect(await plain.json()).toEqual({ confirm: true })
    await withReason('  Kunde hat gekündigt ', async () => {
      expect(await (await addReason(post({ confirm: true }, 'DELETE'))).json()).toEqual({ confirm: true, reason: 'Kunde hat gekündigt' })
      expect(await (await addReason(post({ confirm: false }))).json()).toEqual({ confirm: false }) // the plan needs no reason
      expect(await (await addReason(post({ confirm: true, reason: 'eigener Grund' }))).json()).toEqual({ confirm: true, reason: 'eigener Grund' }) // purge now brings its own
      const get = new Request('http://localhost/api/v1/services', { method: 'GET' })
      expect(await addReason(get)).toBe(get)
    })
    expect(await (await addReason(post({ confirm: true }))).json()).toEqual({ confirm: true }) // nothing pending any more
  })

  it('leaves a request without a JSON body alone and an empty reason is not sent', async () => {
    await withReason('', async () => {
      const r = post({ confirm: true })
      expect(await (await addReason(r)).json()).toEqual({ confirm: true })
    })
    await withReason('Grund', async () => {
      const empty = new Request('http://localhost/api/v1/services/1/start', { method: 'POST' })
      expect(await addReason(empty)).toBe(empty)
    })
  })
})

describe('a passkey as the confirmation (deletion policy confirmMethod: passkey)', () => {
  it('recognizes only the passkey problem', async () => {
    expect(await isPasskeyRequired(problem(403, 'auth.passkey_required'))).toBe(true)
    expect(await isPasskeyRequired(problem(403, 'auth.reauth_required'))).toBe(false)
    expect(await isPasskeyRequired(problem(401, 'auth.passkey_required'))).toBe(false)
  })

  it('asks for a passkey (not the password dialog) and retries once with the new proof', async () => {
    const base = vi.fn(async (r: Request) => (r.headers.get(REAUTH_HEADER) === 'tok-passkey' ? new Response('{}', { status: 200 }) : problem(403, 'auth.passkey_required')))
    const ask = vi.fn(async (opts?: { passkeyOnly?: boolean }) => (opts?.passkeyOnly ? 'tok-passkey' : 'tok-password'))
    const res = await withReauth(base, ask, () => 'tok-password')(post({ confirm: true }, 'DELETE'))
    expect(res.status).toBe(200)
    expect(ask).toHaveBeenCalledWith({ passkeyOnly: true })
    expect(base).toHaveBeenCalledTimes(2)
  })

  it('a plain reauth problem still opens the normal dialog', async () => {
    const base = vi.fn(async (r: Request) => (r.headers.has(REAUTH_HEADER) ? new Response('{}', { status: 200 }) : problem(403, 'auth.reauth_required')))
    const ask = vi.fn(async (_opts?: { passkeyOnly?: boolean }) => 'tok')
    await withReauth(base, ask, () => null)(post({ confirm: true }))
    expect(ask).toHaveBeenCalledWith(undefined)
  })

  it('the dialog drops a cached password proof when a passkey is needed', async () => {
    storeReauthToken('cached-password', new Date(Date.now() + 120_000).toISOString())
    expect(currentReauthToken()).toBe('cached-password')
    const pending = requestReauth({ passkeyOnly: true })
    expect(currentReauthToken()).toBeNull()
    expect(reauthPrompt.value?.passkeyOnly).toBe(true)
    reauthPrompt.value?.settle('new-passkey-proof')
    expect(await pending).toBe('new-passkey-proof')
  })
})

describe('the setting is reachable and described', () => {
  it('has a hub entry in the security group that opens the generic section', () => {
    const e = HUB.find((x) => x.id === 'deletion')!
    expect(e.group).toBe('security')
    expect(e.params).toEqual({ section: 'deletion' })
    expect(e.capabilities).toContain('settings.read')
    const status = e.status!({ deletion: { requireReason: true, confirmMethod: 'passkey' } }, (k, p) => `${k}${p ? JSON.stringify(p) : ''}`)
    expect(status).toContain('hub.status.deletion')
    expect(status).toContain('hub.status.deletion_method_passkey')
    expect(e.status!({}, (k) => k)).toBeNull()
  })

  it('explains in all four languages that the second signature of nexusd stays', () => {
    const dir = join(__dirname, '..', 'i18n', 'parts')
    for (const lang of ['de', 'en', 'fr', 'es']) {
      const msgs = Object.assign({}, ...readdirSync(dir).filter((f) => f.endsWith(`.${lang}.json`)).map((f) => JSON.parse(readFileSync(join(dir, f), 'utf8'))))
      expect(msgs['settings.deletion.help'], lang).toMatch(/nexusd/)
      expect(msgs['deletion.policy.second_signature'], lang).toMatch(/nexusd/)
      for (const k of ['label', 'hint', 'help', 'example']) {
        expect(msgs[`settings.deletion.requireReason.${k}`], `${lang} ${k}`).toBeTruthy()
        expect(msgs[`settings.deletion.confirmMethod.${k}`], `${lang} ${k}`).toBeTruthy()
        expect(msgs[`deletion.reason.${k}`], `${lang} ${k}`).toBeTruthy()
      }
      for (const o of ['password', 'passkey']) expect(msgs[`settings.deletion.confirmMethod.option.${o}`]).toBeTruthy()
    }
  })
})
