<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Mail, CreditCard, PackageCheck, ClipboardList, ShieldAlert } from 'lucide-vue-next'
import { api } from '@/api/client'
import { errorMessage, unwrap } from '@/composables/useApi'
import { openHosted } from '@/utils/money'
import SignupShell from '@/components/domain/SignupShell.vue'
import FriendlyEmpty from '@/components/customer/FriendlyEmpty.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import type { S } from '@/api/types'

/** The link from the e-mail: swaps the one-time token for the hosted payment page. Nothing is created before payment is confirmed. */
const route = useRoute()
const { t } = useI18n()
const result = ref<S['SignupVerified']>()
const error = ref('')
const loading = ref(true)
const wentOn = ref(false)

onMounted(async () => {
  const q = route.query.token
  const token = Array.isArray(q) ? q[0] : q
  if (!token) { error.value = t('signup.verify.missing'); loading.value = false; return }
  try { result.value = await unwrap(api.POST('/signup/verify', { body: { token } })) } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
})

const steps = computed<HowStep[]>(() => [
  { id: 'plan', label: t('signup.how.plan'), icon: ClipboardList },
  { id: 'mail', label: t('signup.how.mail'), icon: Mail },
  { id: 'pay', label: t('signup.how.pay'), icon: CreditCard },
  { id: 'ready', label: t('signup.how.ready'), icon: PackageCheck },
])
function pay() {
  if (!openHosted(result.value?.checkoutUrl)) error.value = t('billing.session_invalid')
  else wentOn.value = true
}
</script>

<template>
  <SignupShell>
    <Skeleton v-if="loading" :lines="4" />
    <FriendlyEmpty v-else-if="error" :icon="ShieldAlert" :title="t('signup.verify.failed')" :text="error">
      <Button variant="primary" to="/signup">{{ t('signup.verify.again') }}</Button>
    </FriendlyEmpty>
    <Card v-else-if="result" :title="t('signup.verify.title')">
      <StepIntro :what="t('signup.verify.what')" :next="t('signup.verify.next')" />
      <HowItWorks :steps="steps" current="pay" :label="t('signup.how.label')" />
      <p class="muted small">{{ t('signup.verify.hosted') }}</p>
      <div class="act">
        <Button variant="primary" :icon="CreditCard" @click="pay">{{ t('signup.verify.pay') }}</Button>
        <Button variant="ghost" :to="`/signup/${result.statusToken}`">{{ t('signup.verify.status') }}</Button>
      </div>
      <p v-if="wentOn" class="muted" role="status">{{ t('signup.verify.redirecting') }}</p>
    </Card>
  </SignupShell>
</template>

<style scoped>
.act { display: flex; gap: var(--sp-2); flex-wrap: wrap; margin-top: var(--sp-3); }
</style>
