import { computed, ref } from 'vue'
import { api, getToken, setToken, setUnauthorizedHandler } from '@/api/client'
import { setLocale, isLocale } from '@/i18n'
import { unwrap } from './useApi'
import { useNotifications } from './useNotifications'
import type { Locale, Me } from '@/api/types'

export type ViewName = 'studio' | 'workbench' | 'operator'

const me = ref<Me | null>(null)
const token = ref(getToken())

const views = computed<ViewName[]>(() => {
  const m = me.value
  if (!m) return []
  const list: ViewName[] = []
  if (m.capabilities.includes('system.read')) list.push('operator')
  if (m.memberships.some((x) => x.role === 'developer' || x.role === 'admin')) list.push('workbench')
  if (m.memberships.length > 0 || list.length === 0) list.push('studio')
  return list
})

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

export function useAuth() {
  return { me, token, views, defaultView: computed(() => views.value[0]), fetchMe, login, logout, clearSession, changeLocale }
}
