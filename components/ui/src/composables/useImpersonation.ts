import { ref } from 'vue'
import { i18n } from '@/i18n'
import { impersonation, isImpersonating, leaveImpersonation, stopImpersonation, viewOnly, enterImpersonation, type ImpersonationSession } from '@/api/impersonation'
import { useAuth } from './useAuth'
import { useToasts } from './useToasts'

/**
 * Return to the operator: DELETE the session (unless it already expired), restore the operator token,
 * reload /me and go back to the page the operator came from.
 */
export async function returnToOperator(reason: 'manual' | 'expired' = 'manual'): Promise<void> {
  const { fetchMe, clearSession } = useAuth()
  const { push } = useToasts()
  const back = reason === 'expired' ? leaveImpersonation() : await stopImpersonation()
  try { await fetchMe() } catch { clearSession(); return }
  const { router } = await import('@/router')
  await router.push(back)
  push(i18n.global.t(reason === 'expired' ? 'impersonation.expired_toast' : 'impersonation.ended_toast'), reason === 'expired' ? 'info' : 'ok')
}

/** Switches the app into the customer's portal using the freshly created session. */
export async function enterCustomerPortal(session: ImpersonationSession, returnTo: string): Promise<void> {
  const { fetchMe } = useAuth()
  enterImpersonation(session, returnTo)
  await fetchMe()
  const { router } = await import('@/router')
  await router.push('/')
}

/** Customer id for which the shell opens the "Als Kunde ansehen" dialog (set by the command palette). */
export const impersonateRequest = ref<string | null>(null)

export function useImpersonation() {
  return { impersonateRequest, impersonation, isImpersonating, viewOnly, returnToOperator, enterCustomerPortal }
}
