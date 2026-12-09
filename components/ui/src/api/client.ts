import createClient from 'openapi-fetch'
import type { paths } from './schema'
import { currentReauthToken, requestReauth } from './gate'
import { addReason } from './deletionReason'
import { useToasts } from '@/composables/useToasts'
import { i18n } from '@/i18n'

/**
 * HP-04: the sign-in session lives in the HttpOnly cookie `__Host-nexus_session` (set by the server, never readable here). Script-held is only a
 * Bearer token that replaces it for one tab: the impersonation token (sessionStorage, short-lived). Writes repeat the readable CSRF cookie in `X-Nexus-Csrf`.
 */
const TOKEN_KEY = 'nexus.token'
const CSRF_COOKIE = '__Host-nexus_csrf'
export const CSRF_HEADER = 'X-Nexus-Csrf'
const BASE = '/api/v1'
export const REAUTH_HEADER = 'X-Nexus-Reauth'

try { localStorage.removeItem(TOKEN_KEY) } catch { /* the token of older versions never stays in localStorage */ }

/** The Bearer token of this tab (impersonation), null when the session cookie applies. */
export function getToken(): string | null {
  try { return sessionStorage.getItem(TOKEN_KEY) } catch { return null }
}

export function setToken(token: string | null) {
  try {
    if (token) sessionStorage.setItem(TOKEN_KEY, token)
    else sessionStorage.removeItem(TOKEN_KEY)
  } catch { /* storage unavailable: lasts until reload */ }
}

/** The CSRF value of the session cookie (readable on purpose); null without a cookie session. */
export function csrfToken(): string | null {
  try {
    const m = document.cookie.split(/;\s*/).find((c) => c.startsWith(CSRF_COOKIE + '='))
    return m ? decodeURIComponent(m.slice(CSRF_COOKIE.length + 1)) || null : null
  } catch { return null }
}

/** True while a session exists: the tab's Bearer token or the cookie session (seen through its CSRF cookie). */
export function hasSession(): boolean {
  return getToken() !== null || csrfToken() !== null
}

/** Headers every own call needs: the tab's Bearer token if any, else the CSRF value of the cookie session. */
export function authHeaders(): Record<string, string> {
  const token = getToken()
  if (token) return { Authorization: `Bearer ${token}` }
  const csrf = csrfToken()
  return csrf ? { [CSRF_HEADER]: csrf } : {}
}

let onUnauthorized: () => void = () => {}
export function setUnauthorizedHandler(fn: () => void) { onUnauthorized = fn }

/** A 401 on these calls means "wrong credentials / code", not an expired session. */
const CREDENTIAL_CALLS = /\/auth\/(login|mfa\/verify|passkey\/verify|reauth|accept-invitation)$/

/** True for the problem a sensitive operation answers when `X-Nexus-Reauth` is missing or expired. */
export async function isReauthRequired(response: Response): Promise<boolean> {
  if (response.status !== 403) return false
  try {
    const body = (await response.clone().json()) as { code?: string }
    return body.code === 'auth.reauth_required'
  } catch { return false }
}

/** True for the problem a destructive operator action answers when the deletion policy wants a passkey and the proof was a password or code. */
export async function isPasskeyRequired(response: Response): Promise<boolean> {
  if (response.status !== 403) return false
  try {
    const body = (await response.clone().json()) as { code?: string }
    return body.code === 'auth.passkey_required'
  } catch { return false }
}

type FetchFn = (request: Request) => Promise<Response>

/**
 * Global reauth interceptor: when the server answers `403 auth.reauth_required`, the ReauthDialog asks for password,
 * TOTP or passkey; the call is repeated once with `X-Nexus-Reauth`. A still valid token is sent along proactively,
 * so one confirmation covers the next 5 minutes.
 */
export function withReauth(base: FetchFn, ask: (opts?: { passkeyOnly?: boolean }) => Promise<string | null> = requestReauth, valid: () => string | null = currentReauthToken): FetchFn {
  return async (request) => {
    const retry = request.clone()
    const token = valid()
    if (token && !request.headers.has(REAUTH_HEADER)) request.headers.set(REAUTH_HEADER, token)
    const response = await base(request)
    // the deletion policy wants a passkey: the cached password proof is dropped and the dialog offers the passkey only
    const passkey = !(await isReauthRequired(response)) && (await isPasskeyRequired(response))
    if (!passkey && !(await isReauthRequired(response))) return response
    const fresh = await ask(passkey ? { passkeyOnly: true } : undefined)
    if (!fresh) return response
    retry.headers.set(REAUTH_HEADER, fresh)
    return base(retry)
  }
}

export const api = createClient<paths>({ baseUrl: BASE, fetch: withReauth((r) => globalThis.fetch(r)) })

api.use({
  async onRequest({ request }) {
    for (const [k, v] of Object.entries(authHeaders())) request.headers.set(k, v)
    return addReason(request) // the reason of an operator's destructive action (deletion policy)
  },
  onResponse({ request, response }) {
    if (response.status === 401 && !CREDENTIAL_CALLS.test(new URL(request.url, 'http://x').pathname)) onUnauthorized()
    if (response.status === 403) {
      // View-only impersonation: friendly hint instead of a raw error (the UI disables writes up front, this is the safety net).
      void response.clone().json().then((b: { code?: string }) => {
        if (b?.code === 'impersonation.read_only') useToasts().push(i18n.global.t('impersonation.read_only'), 'info')
      }).catch(() => {})
    }
    return response
  },
})

/**
 * Executes an API call described by the server (assistant `plan.call`). Only relative API paths are
 * allowed; the path must stay below /api/v1 and is never taken from user input.
 */
export async function rawCall(method: string, path: string, body?: unknown) {
  const clean = path.replace(/^\/api\/v1/, '')
  if (!clean.startsWith('/') || clean.startsWith('//') || clean.includes('..')) throw new Error('invalid call path')
  const headers: Record<string, string> = { Accept: 'application/json, application/problem+json' }
  Object.assign(headers, authHeaders())
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  const send = withReauth((r) => globalThis.fetch(r))
  const response = await send(new Request(new URL(BASE + clean, globalThis.location?.href ?? 'http://localhost'), { method: method.toUpperCase(), headers, body: body === undefined ? undefined : JSON.stringify(body) }))
  if (response.status === 401) onUnauthorized()
  const text = await response.text()
  let parsed: unknown
  try { parsed = text ? JSON.parse(text) : undefined } catch { parsed = undefined }
  return response.ok ? { data: parsed, error: undefined, response } : { data: undefined, error: parsed ?? {}, response }
}
