import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useAuth } from './useAuth'
import type { Me } from '@/api/types'

/** Customers the person may bill for: customer-scoped memberships that hold `billing.read`. */
export function billingCustomers(me: Me | null | undefined): { id: string; name: string }[] {
  return (me?.memberships ?? [])
    .filter((m) => m.scope === 'customer' && m.id && m.capabilities.includes('billing.read'))
    .map((m) => ({ id: m.id as string, name: m.name ?? m.id as string }))
}

/**
 * Customer whose billing is shown: `?customerId=` (the server still checks access) or the first billing customer of the
 * person. Nothing else from the URL is used.
 */
export function useBillingCustomer() {
  const route = useRoute()
  const { me, can } = useAuth()
  const customers = computed(() => billingCustomers(me.value))
  const customerId = computed(() => {
    const q = route.query.customerId
    const fromQuery = Array.isArray(q) ? q[0] : q
    return fromQuery || customers.value[0]?.id || ''
  })
  const canCheckout = computed(() => can('billing.checkout'))
  return { customers, customerId, canCheckout }
}
