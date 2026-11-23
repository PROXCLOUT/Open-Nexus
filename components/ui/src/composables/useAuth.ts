import { computed, ref } from 'vue'
import { api, getToken, setToken, setUnauthorizedHandler } from '@/api/client'
import { setLocale, isLocale } from '@/i18n'
import { unwrap } from './useApi'
import { useNotifications } from './useNotifications'
import { usePrefs } from './usePrefs'
import { groupedNav, hasAnyCapability, hasCapability } from '@/nav'
import type { Locale, Me } from '@/api/types'

const me = ref<Me | null>(null)
const token = ref(getToken())
const { simpleMode } = usePrefs()

const capabilities = computed(() => me.value?.capabilities ?? [])
const navGroups = computed(() => groupedNav(capabilities.value))
const isOperator = computed(() => capabilities.value.includes('system.read'))
/** Technical users may see deployments, logs and environment; others get plain-language pages. */
const isTechnical = computed(() => isOperator.value || capabilities.value.includes('service.env.read'))
/** Customer mode: plain language, no technical tabs. Technical users can opt in via the user menu. */
const simple = computed(() => !isTechnical.value || simpleMode.value)

function can(...needed: string[]): boolean {
  return hasAnyCapability(capabilities.value, needed)
}

async function fetchMe() {
  me.value = await unwrap(api.GET('/me'))
  if (isLocale(me.value.locale)) setLocale(me.value.locale)
}

async function login(email: string, password: string) {
  const res = await unwrap(api.POST('/auth/login', { body: { email, password } }))
  if (!res.token) throw new Error('missing token')
  setToken(res.token)
  token.value = res.token
  await fetchMe()
}

/** Forget the session locally (token already invalid or revoked). */
function clearSession() {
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
  setLocale(locale)
  if (me.value) me.value = await unwrap(api.PATCH('/me', { body: { locale } }))
}

setUnauthorizedHandler(clearSession)

export { hasCapability }

export function useAuth() {
  return { me, token, capabilities, navGroups, isOperator, isTechnical, simple, can, fetchMe, login, logout, clearSession, changeLocale }
}
