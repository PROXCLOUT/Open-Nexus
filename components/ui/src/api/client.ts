import createClient from 'openapi-fetch'
import type { paths } from './schema'

const TOKEN_KEY = 'nexus.token'
const BASE = '/api/v1'

export function getToken(): string | null {
  try { return localStorage.getItem(TOKEN_KEY) } catch { return null }
}

export function setToken(token: string | null) {
  try {
    if (token) localStorage.setItem(TOKEN_KEY, token)
    else localStorage.removeItem(TOKEN_KEY)
  } catch { /* storage unavailable: session lasts until reload */ }
}

let onUnauthorized: () => void = () => {}
export function setUnauthorizedHandler(fn: () => void) { onUnauthorized = fn }

export const api = createClient<paths>({ baseUrl: BASE })

api.use({
  onRequest({ request }) {
    const token = getToken()
    if (token) request.headers.set('Authorization', `Bearer ${token}`)
    return request
  },
  onResponse({ request, response }) {
    // A 401 on login itself means wrong credentials, not an expired session.
    if (response.status === 401 && !request.url.endsWith('/auth/login')) onUnauthorized()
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
  const token = getToken()
  if (token) headers.Authorization = `Bearer ${token}`
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  const response = await fetch(BASE + clean, { method: method.toUpperCase(), headers, body: body === undefined ? undefined : JSON.stringify(body) })
  if (response.status === 401) onUnauthorized()
  const text = await response.text()
  let parsed: unknown
  try { parsed = text ? JSON.parse(text) : undefined } catch { parsed = undefined }
  return response.ok ? { data: parsed, error: undefined, response } : { data: undefined, error: parsed ?? {}, response }
}
