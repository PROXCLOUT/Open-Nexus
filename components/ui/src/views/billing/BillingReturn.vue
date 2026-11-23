<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { Loader2, CheckCircle2, Clock, XCircle, Search, ShieldCheck, Receipt } from 'lucide-vue-next'
import { api, unwrap } from '@/composables/useApi'
import { useBillingCustomer } from '@/composables/useBillingCustomer'
import { useBillingReturn } from '@/composables/useBillingReturn'
import PageHeader from '@/components/domain/PageHeader.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/**
 * Landing page after the hosted payment page. It only says "we are checking": the redirect proves nothing, so no query
 * parameter is read here (not `success`, not `session_id`). The text follows the verified billing status of the API.
 */
const { t } = useI18n()
const { customerId } = useBillingCustomer()
const { state, start } = useBillingReturn({
  load: () => unwrap(api.GET('/customers/{customerId}/billing', { params: { path: { customerId: customerId.value } } })),
  refresh: () => unwrap(api.POST('/customers/{customerId}/billing/refresh', { params: { path: { customerId: customerId.value } } })),
})
onMounted(() => { if (customerId.value) start() })

const icon = computed(() => ({ checking: Loader2, slow: Clock, confirmed: CheckCircle2, expired: XCircle, error: XCircle })[state.value])
const steps = computed<HowStep[]>(() => [
  { id: 'paid', label: t('billing.return.step_paid'), icon: Receipt },
  { id: 'check', label: t('billing.return.step_check'), icon: Search },
  { id: 'done', label: t('billing.return.step_done'), icon: ShieldCheck },
])
const current = computed(() => (state.value === 'confirmed' ? 'end' : 'check'))
</script>

<template>
  <PageHeader :title="t('billing.return.title')" />
  <Card>
    <StepIntro :what="t('billing.return.what')" :next="t('billing.return.next')" />
    <div class="state" role="status" aria-live="polite">
      <component :is="icon" :size="28" aria-hidden="true" :class="{ spin: state === 'checking' }" />
      <div>
        <strong>{{ t(`billing.return.${state}`) }}</strong>
        <p class="muted">{{ t(`billing.return.${state}_hint`) }}</p>
      </div>
    </div>
    <HowItWorks :steps="steps" :current="current" :label="t('billing.return.steps')" />
    <div class="act">
      <Button v-if="state === 'confirmed' || state === 'expired' || state === 'error'" variant="primary" to="/billing">{{ t('billing.return.back') }}</Button>
    </div>
  </Card>
</template>

<style scoped>
.state { display: flex; gap: var(--sp-3); align-items: center; margin: var(--sp-4) 0; }
.state p { margin: 0; }
.act { margin-top: var(--sp-4); }
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }
</style>
