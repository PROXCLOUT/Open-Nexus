<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Mail, UserPlus, CreditCard, PackageCheck, ClipboardList, Ban } from 'lucide-vue-next'
import { api } from '@/api/client'
import { ApiError, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { formatMoney, safeHttps } from '@/utils/money'
import SignupShell from '@/components/domain/SignupShell.vue'
import LoadState from '@/components/domain/LoadState.vue'
import FriendlyEmpty from '@/components/customer/FriendlyEmpty.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import Field from '@/components/ui/Field.vue'
import type { Locale, S } from '@/api/types'

/** Self-service sign-up: pick a plan, tell us who you are, confirm by e-mail, pay on the hosted page. No account exists until the payment is confirmed. */
const { t, locale } = useI18n()
const { data, loading, error, reload } = useLoad(async () => {
  try { return await unwrap(api.GET('/signup/plans')) } catch (e) {
    if (e instanceof ApiError && e.problem.code === 'signup.disabled') return null
    throw e
  }
})

const form = reactive({ planId: '', interval: 'month' as 'month' | 'year', customerName: '', contactName: '', email: '', acceptTerms: false })
const busy = ref(false)
const fail = ref('')
const sent = ref(false)

const plans = computed(() => data.value?.items ?? [])
const termsUrl = computed(() => safeHttps(data.value?.termsUrl))
const privacyUrl = computed(() => safeHttps(data.value?.privacyUrl))
const hasYear = computed(() => plans.value.some((p) => p.prices.some((x) => x.interval === 'year')))
const priceOf = (p: S['SignupPlan']) => p.prices.find((x) => x.interval === form.interval)
const ready = computed(() => !!form.planId && form.customerName.trim().length >= 2 && /\S+@\S+\.\S+/.test(form.email) && (!data.value?.termsUrl || form.acceptTerms))

const steps = computed<HowStep[]>(() => [
  { id: 'plan', label: t('signup.how.plan'), icon: ClipboardList },
  { id: 'mail', label: t('signup.how.mail'), icon: Mail },
  { id: 'pay', label: t('signup.how.pay'), icon: CreditCard },
  { id: 'ready', label: t('signup.how.ready'), icon: PackageCheck },
])

async function submit() {
  busy.value = true
  fail.value = ''
  try {
    await unwrap(api.POST('/signup', { body: {
      email: form.email.trim(), customerName: form.customerName.trim(), contactName: form.contactName.trim() || null, planId: form.planId,
      interval: form.interval, locale: locale.value as Locale, acceptTerms: form.acceptTerms,
    } }))
    sent.value = true
  } catch (e) { fail.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <SignupShell>
    <LoadState :loading="loading" :error="error" :ready="data !== undefined" @retry="reload">
      <FriendlyEmpty v-if="data === null" :icon="Ban" :title="t('signup.disabled')" :text="t('signup.disabled_hint')">
        <Button variant="primary" to="/login">{{ t('auth.login') }}</Button>
      </FriendlyEmpty>

      <Card v-else-if="sent" :title="t('signup.sent.title')">
        <HowItWorks :steps="steps" current="mail" :label="t('signup.how.label')" />
        <p class="lead">{{ t('signup.sent.text', { email: form.email }) }}</p>
        <p class="muted">{{ t('signup.sent.hint') }}</p>
      </Card>

      <form v-else class="col" @submit.prevent="submit">
        <h1>{{ t('signup.title') }}</h1>
        <StepIntro :what="t('signup.intro.what')" :next="t('signup.intro.next')" />
        <HowItWorks :steps="steps" current="plan" :label="t('signup.how.label')" />

        <Card :title="t('signup.plan.title')">
          <div v-if="hasYear" class="seg" role="group" :aria-label="t('signup.interval')">
            <button v-for="i in (['month', 'year'] as const)" :key="i" type="button" :aria-pressed="form.interval === i" @click="form.interval = i">{{ t(`billing.interval.${i}`) }}</button>
          </div>
          <div class="plans" role="radiogroup" :aria-label="t('signup.plan.title')">
            <label v-for="p in plans" :key="p.planId" class="plan" :class="{ on: form.planId === p.planId }">
              <input v-model="form.planId" type="radio" name="plan" :value="p.planId" class="sr-only" />
              <strong>{{ p.name }}</strong>
              <span v-if="p.description" class="muted small">{{ p.description }}</span>
              <span class="price">{{ priceOf(p) ? formatMoney(priceOf(p)!.amount, priceOf(p)!.currency) : '–' }}<small v-if="priceOf(p)"> / {{ t(`billing.interval_unit.${form.interval}`) }}</small></span>
              <span v-if="priceOf(p)?.trialDays" class="small ok">{{ t('signup.plan.trial', { days: priceOf(p)!.trialDays }) }}</span>
              <span v-if="priceOf(p)" class="muted small">{{ priceOf(p)!.taxIncluded ? t('signup.plan.tax_included') : t('signup.plan.tax_excluded') }}</span>
              <span class="muted small">{{ t('signup.plan.limits', { memory: p.limits.memoryMB, disk: p.limits.diskGB, services: p.limits.maxServices }) }}</span>
            </label>
          </div>
        </Card>

        <Card :title="t('signup.who.title')">
          <div class="form">
            <TextField v-model="form.customerName" required :min="2" autocomplete="organization" :label="t('signup.who.customer')" :hint="t('signup.who.customer_hint')" :help="t('signup.who.customer_help')" :example="t('signup.who.customer_example')" />
            <TextField v-model="form.contactName" autocomplete="name" :label="t('signup.who.contact')" :hint="t('signup.who.contact_hint')" :help="t('signup.who.contact_help')" :example="t('signup.who.contact_example')" />
            <TextField v-model="form.email" type="email" required autocomplete="email" :label="t('signup.who.email')" :hint="t('signup.who.email_hint')" :help="t('signup.who.email_help')" :example="t('signup.who.email_example')" />
            <Field v-if="data?.termsUrl" v-slot="{ id }" :label="t('signup.terms.title')" :hint="t('signup.terms.hint')" required>
              <label class="terms">
                <input :id="id" v-model="form.acceptTerms" type="checkbox" required />
                <span>{{ t('signup.terms.accept') }}
                  <a v-if="termsUrl" :href="termsUrl" target="_blank" rel="noopener noreferrer">{{ t('signup.terms.link') }}</a>
                  <template v-if="privacyUrl"> · <a :href="privacyUrl" target="_blank" rel="noopener noreferrer">{{ t('signup.terms.privacy') }}</a></template>
                </span>
              </label>
            </Field>
          </div>
        </Card>
        <p v-if="fail" class="err" role="alert">{{ fail }}</p>
        <div><Button variant="primary" type="submit" :icon="UserPlus" :busy="busy" :disabled="!ready">{{ t('signup.go') }}</Button></div>
        <p class="muted small">{{ t('signup.already') }} <RouterLink to="/login">{{ t('auth.login') }}</RouterLink></p>
      </form>
    </LoadState>
  </SignupShell>
</template>

<style scoped>
.col { display: grid; gap: var(--sp-4); }
h1 { font-size: var(--fs-xl); }
.seg { display: flex; gap: var(--sp-1); margin-bottom: var(--sp-3); }
.seg button { min-height: var(--touch); padding: 0 var(--sp-4); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text-2); font: inherit; cursor: pointer; }
.seg button[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); border-color: transparent; font-weight: 600; }
.plans { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr)); }
.plan { display: grid; gap: var(--sp-1); align-content: start; padding: var(--sp-3) var(--sp-4); border: 2px solid var(--border); border-radius: var(--radius-l); cursor: pointer; background: var(--surface); min-height: var(--touch); }
.plan:hover { border-color: var(--border-strong); }
.plan.on { border-color: var(--accent); background: var(--accent-soft); }
.plan:has(input:focus-visible) { outline: 3px solid var(--focus); outline-offset: 2px; }
.price { font-size: var(--fs-xl); font-weight: 700; font-variant-numeric: tabular-nums; }
.price small { font-size: var(--fs-s); font-weight: 400; color: var(--text-2); }
.ok { color: var(--ok); font-weight: 600; }
.terms { display: flex; gap: var(--sp-2); align-items: flex-start; min-height: var(--touch); }
.terms input { width: 1.25rem; height: 1.25rem; margin-top: 0.15rem; accent-color: var(--accent-fill); flex: none; }
.lead { font-size: var(--fs-l); margin: var(--sp-4) 0 var(--sp-2); }
</style>
