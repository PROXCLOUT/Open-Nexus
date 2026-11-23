<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Mail, CreditCard, Search, Settings2, PartyPopper, XCircle, Loader2, Clock } from 'lucide-vue-next'
import { api } from '@/api/client'
import { errorMessage, unwrap } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import SignupShell from '@/components/domain/SignupShell.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import type { S } from '@/api/types'

/** "Konto wird eingerichtet": shows progress only. The account exists once the provider's confirmation arrived (webhook), not before. */
const props = defineProps<{ token: string }>()
const { t } = useI18n()
const status = ref<S['SignupStatus']['status']>('awaiting_payment')
const error = ref('')

const { stop } = usePolling(async () => {
  try {
    status.value = (await unwrap(api.GET('/signup/{signupToken}', { params: { path: { signupToken: props.token } } }))).status
    error.value = ''
    if (['completed', 'expired', 'payment_failed'].includes(status.value)) stop()
  } catch (e) { error.value = errorMessage(e); stop() }
}, 3000)

const ORDER = ['pending_verification', 'awaiting_payment', 'awaiting_confirmation', 'provisioning', 'completed'] as const
const failed = computed(() => status.value === 'expired' || status.value === 'payment_failed')
const steps = computed<HowStep[]>(() => [
  { id: 'pending_verification', label: t('billing.signup_status.pending_verification'), icon: Mail },
  { id: 'awaiting_payment', label: t('billing.signup_status.awaiting_payment'), icon: CreditCard },
  { id: 'awaiting_confirmation', label: t('billing.signup_status.awaiting_confirmation'), icon: Search },
  { id: 'provisioning', label: t('billing.signup_status.provisioning'), icon: Settings2 },
  { id: 'completed', label: t('billing.signup_status.completed'), icon: PartyPopper },
])
const current = computed(() => (status.value === 'completed' ? 'end' : failed.value ? undefined : (ORDER as readonly string[]).includes(status.value) ? status.value : 'awaiting_payment'))
const icon = computed(() => (failed.value ? XCircle : status.value === 'completed' ? PartyPopper : status.value === 'awaiting_payment' ? Clock : Loader2))
</script>

<template>
  <SignupShell>
    <Card :title="t('signup.status.title')">
      <StepIntro :what="t('signup.status.what')" :next="t('signup.status.next')" />
      <div class="state" role="status" aria-live="polite">
        <component :is="icon" :size="28" aria-hidden="true" :class="{ spin: icon === Loader2 }" />
        <div>
          <strong>{{ error ? t('signup.status.unknown') : t(`billing.signup_status.${status}`) }}</strong>
          <p class="muted">{{ error || t(`billing.signup_status.${status}_hint`) }}</p>
        </div>
      </div>
      <HowItWorks v-if="!failed && !error" :steps="steps" :current="current" :label="t('signup.how.label')" />
      <div class="act">
        <Button v-if="status === 'completed'" variant="primary" to="/login">{{ t('signup.status.to_login') }}</Button>
        <Button v-if="failed || error" variant="primary" to="/signup">{{ t('signup.verify.again') }}</Button>
      </div>
    </Card>
  </SignupShell>
</template>

<style scoped>
.state { display: flex; gap: var(--sp-3); align-items: center; margin: var(--sp-4) 0; }
.state p { margin: 0; }
.act { margin-top: var(--sp-4); }
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }
</style>
