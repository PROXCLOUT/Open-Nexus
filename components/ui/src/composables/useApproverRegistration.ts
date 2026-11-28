import { ref } from 'vue'
import { api } from '@/api/client'
import { errorMessage, unwrap } from '@/composables/useApi'

/**
 * "Freigabe-Passkey einrichten" (Administrators): the control plane issues a link to the registration mode of nexusd's approval page. The link carries a
 * single-use access ticket in its FRAGMENT (never in a query, never logged by a server); without it the page shows nothing. The page is opened in its own
 * window (nothing is handed back: the console command is the result); the popup blocker is detected by the return value.
 */
export function useApproverRegistration() {
  const busy = ref(false)
  const error = ref('')
  /** the link, kept when the browser blocked the window so the person can open it with a click */
  const url = ref('')
  /** the browser blocked the window: show the button */
  const blocked = ref(false)

  /** Asks for the link (the client asks for a fresh confirmation by itself) and opens the page. */
  async function start(): Promise<boolean> {
    busy.value = true
    error.value = ''
    url.value = ''
    blocked.value = false
    try {
      const link = await unwrap(api.POST('/auth/approver-registration'))
      url.value = link.url
      blocked.value = !open()
      return !blocked.value
    } catch (e) {
      error.value = errorMessage(e)
      return false
    } finally {
      busy.value = false
    }
  }

  /** Opens the page; false if the browser blocked it (the link stays for a click). */
  function open(): boolean {
    if (!url.value || typeof globalThis.window?.open !== 'function') return false
    const w = window.open(url.value, 'opennexus-approver-registration', 'popup,width=560,height=760')
    return !!w
  }

  return { busy, error, url, blocked, start, open }
}
