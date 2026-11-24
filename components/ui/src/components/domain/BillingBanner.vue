<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CreditCard, AlertTriangle } from 'lucide-vue-next'
import { api } from '@/api/client'
import { unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useBillingCustomer } from '@/composables/useBillingCustomer'
import { useHostedSession } from '@/composables/useHostedSession'
import { formatDate } from '@/utils/format'
import Button from '@/components/ui/Button.vue'
import type { S } from '@/api/types'

/**
 * Payment warning for customers: shown only while a subscription is `past_due`/`unpaid` (status from verified sources).
 * Names the day until which paying avoids a pause; data is never deleted. Hidden without billing access or connector.
 * Usage: `<BillingBanner />` at the top of the shell or the overview.
 */
const { t } = useI18n()
const { can, me } = useAuth()
const { customerId, canCheckout } = useBillingCustomer()
const { busy, openPortal } = useHostedSession(customerId)
const billing = ref<S['CustomerBilling']>()

watch([customerId, () => me.value?.billingEnabled], async ([id]) => {
  billing.value = undefined
  if (!id || !can('billing.read') || !me.value?.billingEnabled) return // without the connector there is nothing to ask (the API answers 409)
  try { billing.value = await unwrap(api.GET('/customers/{customerId}/billing', { params: { path: { customerId: id } } })) } catch { /* no connector or no access: no banner */ }
}, { immediate: true })

const late = computed(() => (billing.value?.subscriptions ?? []).filter((s) => s.status === 'past_due' || s.status === 'unpaid'))
const grace = computed(() => late.value.map((s) => s.graceEndsAt).filter((d): d is string => !!d).sort()[0])
const suspended = computed(() => late.value.some((s) => s.suspendedForNonpayment))
</script>

<template>
  <section v-if="late.length" class="banner" :class="{ hard: suspended }" role="alert" :aria-label="t('billing.banner.label')">
    <AlertTriangle :size="20" aria-hidden="true" class="ic" />
    <div class="txt">
      <strong>{{ suspended ? t('billing.banner.suspended') : t('billing.banner.title') }}</strong>
      <p v-if="grace && !suspended">{{ t('billing.banner.grace', { date: formatDate(grace, 'short') }) }}</p>
      <p>{{ t('billing.banner.data_safe') }}</p>
    </div>
    <Button v-if="canCheckout" variant="primary" :icon="CreditCard" :busy="busy" @click="openPortal">{{ t('billing.update_payment') }}</Button>
  </section>
</template>

<style scoped>
.banner { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; padding: var(--sp-3) var(--sp-4); border: 1px solid color-mix(in srgb, var(--warn) 55%, var(--border)); border-radius: var(--radius-l); background: color-mix(in srgb, var(--warn) 9%, var(--surface)); }
.banner.hard { border-color: color-mix(in srgb, var(--danger) 55%, var(--border)); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
.ic { color: var(--warn); flex: none; }
.hard .ic { color: var(--danger); }
.txt { flex: 1 1 18rem; display: grid; gap: 2px; }
.txt p { margin: 0; font-size: var(--fs-s); color: var(--text-2); }
</style>
