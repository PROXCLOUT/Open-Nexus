import { ref } from 'vue'
import { api, errorMessage, unwrap } from './useApi'
import { useToasts } from './useToasts'
import { i18n } from '@/i18n'
import { clearSession, loadSession, safeDbAdminUrl, saveSession, type StoredDbAdminSession } from '@/utils/dbadmin'

/** Opens and ends phpMyAdmin / Adminer for one database service. Reauthentication is asked for by the API client (`x-reauth`). */
export function useDbAdmin(serviceId: () => string) {
  const { push } = useToasts()
  const session = ref<StoredDbAdminSession | null>(loadSession(serviceId()))
  const busy = ref(false)

  async function open(readOnly: boolean): Promise<void> {
    busy.value = true
    try {
      const id = serviceId()
      const created = await unwrap(api.POST('/services/{serviceId}/database/admin-session', { params: { path: { serviceId: id } }, body: { readOnly } }))
      const url = safeDbAdminUrl(created.url)
      if (url === null) throw new Error('unexpected address')
      const stored: StoredDbAdminSession = { tool: created.tool, url, expiresAt: created.expiresAt, readOnly: created.readOnly ?? readOnly }
      saveSession(id, stored)
      session.value = stored
      // after the reauth dialog the browser may block the new tab: the panel then shows the link "Open again"
      window.open(url, '_blank', 'noopener,noreferrer')
    } catch (e) {
      push(e instanceof Error && !('problem' in e) ? i18n.global.t('error.network') : errorMessage(e), 'danger')
    } finally {
      busy.value = false
    }
  }

  async function stop(): Promise<void> {
    busy.value = true
    try {
      const id = serviceId()
      await unwrap(api.DELETE('/services/{serviceId}/database/admin-session', { params: { path: { serviceId: id } } }))
      clearSession(id)
      session.value = null
      push(i18n.global.t('services.dbadmin.ended'))
    } catch (e) {
      push(errorMessage(e), 'danger')
    } finally {
      busy.value = false
    }
  }

  return { session, busy, open, stop }
}
