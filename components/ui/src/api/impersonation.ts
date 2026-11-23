import { computed, ref } from 'vue'
import { getToken, rawCall, setToken } from './client'

/**
 * Operator -> customer portal (1:1 impersonation). Types are written by hand until `gen:api` carries them
 * (contract: POST /impersonations, GET /impersonations/current, DELETE /impersonations/{id}).
 */
export type ImpersonationMode = 'view' | 'act'

export interface ImpersonationTarget { userId: string; name: string; email: string; customerId: string; customerName: string }
export interface ImpersonationSession {
  id: string
  token: string
  mode: ImpersonationMode
  expiresAt: string
  startedAt: string
  reason: string
  operator: { id: string; name: string }
  target: ImpersonationTarget
  status?: 'active' | 'pending_approval'
  remainingSeconds?: number
}
export interface ImpersonationInput { targetUserId: string; reason: string; mode: ImpersonationMode; durationMinutes: number }

const OPERATOR_TOKEN = 'nexus.operator_token'
const SESSION = 'nexus.impersonation'
const RETURN_TO = 'nexus.impersonation_return'

function sget(key: string): string | null { try { return sessionStorage.getItem(key) } catch { return null } }
function sset(key: string, value: string | null) {
  try { if (value === null) sessionStorage.removeItem(key); else sessionStorage.setItem(key, value) } catch { /* storage unavailable: the session ends with the tab */ }
}

function load(): ImpersonationSession | null {
  const raw = sget(SESSION)
  if (!raw) return null
  try { return JSON.parse(raw) as ImpersonationSession } catch { return null }
}

/** Active impersonation (kept per browser tab; the operator token lives next to it, never in localStorage). */
export const impersonation = ref<ImpersonationSession | null>(load())
export const isImpersonating = computed(() => impersonation.value !== null)
/** View mode: every write would be refused with `impersonation.read_only`, so the UI disables writes up front. */
export const viewOnly = computed(() => impersonation.value?.mode === 'view')

export interface CallResult<T> { data?: T; error?: unknown; response: Response }

/** Creates the session (needs reauth: the global interceptor asks). 201 = active, 202 = waiting for the customer's approval. */
export async function startImpersonation(input: ImpersonationInput): Promise<ImpersonationSession> {
  const res = (await rawCall('POST', '/impersonations', input)) as CallResult<ImpersonationSession>
  if (res.error !== undefined || !res.response.ok) throw await problemOf(res)
  const session = { ...(res.data as ImpersonationSession), status: res.response.status === 202 ? 'pending_approval' as const : 'active' as const }
  return session
}

async function problemOf(res: CallResult<unknown>) {
  const { ApiError } = await import('@/composables/useApi')
  const p = (res.error ?? {}) as { title?: string; code?: string; params?: Record<string, unknown> }
  return new ApiError({ type: 'about:blank', status: res.response.status, title: p.title ?? res.response.statusText, code: p.code ?? 'error.unknown', params: p.params })
}

/** Swaps the bearer token: remembers the operator token and where we came from, then uses the impersonation token. */
export function enterImpersonation(session: ImpersonationSession, returnTo: string) {
  const operator = getToken()
  if (operator && !sget(OPERATOR_TOKEN)) sset(OPERATOR_TOKEN, operator)
  sset(RETURN_TO, returnTo)
  sset(SESSION, JSON.stringify(session))
  setToken(session.token)
  impersonation.value = session
}

/** Restores the operator token. Returns the page the operator came from. */
export function leaveImpersonation(): string {
  const operator = sget(OPERATOR_TOKEN)
  const back = sget(RETURN_TO) ?? '/'
  setToken(operator)
  sset(OPERATOR_TOKEN, null)
  sset(SESSION, null)
  sset(RETURN_TO, null)
  impersonation.value = null
  return back.startsWith('/') && !back.startsWith('//') ? back : '/'
}

/** Ends the session on the server (best effort, with the impersonation token still active), then restores the operator. */
export async function stopImpersonation(): Promise<string> {
  const s = impersonation.value
  if (s) { try { await rawCall('DELETE', `/impersonations/${encodeURIComponent(s.id)}`) } catch { /* expired or offline: the token dies on its own */ } }
  return leaveImpersonation()
}

/** Seconds until expiry, never negative. */
export function secondsLeft(expiresAt: string, now = Date.now()): number {
  return Math.max(0, Math.floor((Date.parse(expiresAt) - now) / 1000))
}

export function formatCountdown(seconds: number): string {
  const m = Math.floor(seconds / 60)
  const s = seconds % 60
  return `${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`
}
