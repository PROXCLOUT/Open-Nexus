import { computed, ref } from 'vue'
import { api, hasSession, setToken, setUnauthorizedHandler } from '@/api/client'
import { setLocale, isLocale } from '@/i18n'
import { unwrap } from './useApi'
import { useNotifications } from './useNotifications'
import { usePrefs } from './usePrefs'
import { groupedNav, hasAnyCapability, hasCapability, moduleOn } from '@/nav'
import { effectiveCapabilities, simpleByDefault } from '@/utils/caps'
import { forgetReauthToken } from '@/api/gate'
import { impersonation } from '@/api/impersonation'
import type { Locale, Me, S } from '@/api/types'

const me = ref<Me | null>(null)
/** Truthy while signed in. The session token itself is in the HttpOnly cookie (HP-04) and never in script reach. */
const token = ref<string | null>(hasSession() ? 'session' : null)
const { simpleMode, simpleDefault } = usePrefs()

/** Union of platform capabilities and the capabilities of every membership: customers and developers navigate by these. */
const capabilities = computed(() => effectiveCapabilities(me.value))
/** Single-owner mode (Einzelbetrieb): no customers, subscriptions, plans or billing in the interface */
const singleOwner = computed(() => me.value?.singleOwnerMode === true)
/** Module switches of the installation (`Me.modules`); everything counts as on until the profile is loaded */
const modules = computed(() => me.value?.modules)
const navGroups = computed(() => groupedNav(capabilities.value, { singleOwner: singleOwner.value, modules: modules.value }))
const isOperator = computed(() => capabilities.value.includes('system.read'))
/** Technical users may see deployments, logs and environment; others get plain-language pages. */
const isTechnical = computed(() => isOperator.value || capabilities.value.includes('service.env.read'))
/** Customer mode: plain language, no technical tabs. Technical users can opt in via the user menu. */
const simple = computed(() => !isTechnical.value || simpleMode.value)

/** Is the module (`mail`, `ai`, `billing` ...) switched on? */
function moduleEnabled(id: string): boolean {
  return moduleOn(modules.value, id)
}

function can(...needed: string[]): boolean {
  return hasAnyCapability(capabilities.value, needed)
}

async function fetchMe() {
  me.value = await unwrap(api.GET('/me'))
  simpleDefault.value = simpleByDefault(me.value)
  if (isLocale(me.value.locale)) await setLocale(me.value.locale)
}

export type MfaChallenge = Extract<S['LoginResult'], { mfaRequired: true }>

async function startSession(_token: string) {
  setToken(null) // the server has set the session cookie; nothing of it is stored here
  token.value = 'session'
  await fetchMe()
}

/** Password step. Returns the MFA challenge when a second factor is needed (no session yet), otherwise signs in. */
async function login(email: string, password: string): Promise<MfaChallenge | null> {
  const res = await unwrap(api.POST('/auth/login', { body: { email, password } }))
  if ('mfaRequired' in res) return res
  await startSession(res.token)
  return null
}

/** Second factor: TOTP code, recovery code or passkey credential. */
async function verifyMfa(body: S['MfaVerifyInput']) {
  const res = await unwrap(api.POST('/auth/mfa/verify', { body }))
  await startSession(res.token)
}

/** Passwordless sign-in with a passkey (options from `POST /auth/passkey/options`). */
async function loginWithPasskey(optionsId: string, credential: S['AuthenticationResponseJSON']) {
  const res = await unwrap(api.POST('/auth/passkey/verify', { body: { optionsId, credential } }))
  await startSession(res.token)
}

/** Forget the session locally (token already invalid or revoked). */
function clearSession() {
  forgetReauthToken()
  setToken(null)
  token.value = null
  me.value = null
  useNotifications().clear()
}

/** Revoke the token on the server (best effort), then clear the session. */
async function logout() {
  try { await api.POST('/auth/logout') } catch { /* offline: the token expires on its own */ }
  clearSession()
}

async function changeLocale(locale: Locale) {
  await setLocale(locale)
  if (me.value) me.value = await unwrap(api.PATCH('/me', { body: { locale } }))
}

// An expired impersonation token must never log the operator out: fall back to the operator session instead.
setUnauthorizedHandler(() => {
  if (impersonation.value) void import('./useImpersonation').then((m) => m.returnToOperator('expired'))
  else clearSession()
})

export { hasCapability }

export function useAuth() {
  return { me, token, capabilities, navGroups, singleOwner, modules, moduleEnabled, isOperator, isTechnical, simple, can, fetchMe, startSession, login, verifyMfa, loginWithPasskey, logout, clearSession, changeLocale }
}
