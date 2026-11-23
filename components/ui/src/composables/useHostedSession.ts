import { ref, type Ref } from 'vue'
import { api } from '@/api/client'
import { errorMessage, unwrap } from './useApi'
import { openHosted } from '@/utils/money'
import { useToasts } from './useToasts'
import { i18n } from '@/i18n'
import type { S } from '@/api/types'

/** Opens the hosted pages of the payment provider (Stripe Checkout / customer portal). Card data never touches the panel. */
export function useHostedSession(customerId: Ref<string>) {
  const busy = ref(false)
  const error = ref('')
  const { push } = useToasts()

  async function go(start: () => Promise<S['HostedSession']>): Promise<boolean> {
    busy.value = true
    error.value = ''
    try {
      const session = await start()
      if (openHosted(session.url)) return true
      error.value = i18n.global.t('billing.session_invalid')
      push(error.value, 'danger')
      return false
    } catch (e) {
      error.value = errorMessage(e)
      push(error.value, 'danger')
      return false
    } finally {
      busy.value = false
    }
  }

  const openPortal = () => go(() => unwrap(api.POST('/customers/{customerId}/billing/portal', { params: { path: { customerId: customerId.value } } })))
  const openCheckout = (body: S['CheckoutRequest']) => go(() => unwrap(api.POST('/customers/{customerId}/billing/checkout', { params: { path: { customerId: customerId.value } }, body })))
  return { busy, error, openPortal, openCheckout }
}
