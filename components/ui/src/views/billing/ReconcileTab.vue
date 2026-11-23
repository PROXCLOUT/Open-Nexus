<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { GitCompareArrows, Cloud, Scale, ShieldCheck } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useJobAction } from '@/composables/useJobAction'
import { formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'

/** Active reconciliation with the provider: reads every linked subscription, catches missed events, reports mismatches (never suspends on its own). */
const { t } = useI18n()
const { run } = useJobAction()
const { data, reload } = useLoad(() => unwrap(api.GET('/system/billing')))
const busy = ref(false)
const steps = computed<HowStep[]>(() => [
  { id: 'ask', label: t('billing.reconcile.step_ask'), icon: Cloud },
  { id: 'compare', label: t('billing.reconcile.step_compare'), icon: Scale },
  { id: 'report', label: t('billing.reconcile.step_report'), icon: ShieldCheck },
])
async function start() {
  busy.value = true
  await run(() => unwrap(api.POST('/system/billing/reconcile')), t('billing.reconcile.done'), () => reload())
  busy.value = false
}
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('billing.reconcile.what')" :next="t('billing.reconcile.next')" />
    <Card :title="t('billing.reconcile.title')">
      <HowItWorks :steps="steps" :label="t('billing.reconcile.title')" />
      <dl class="facts small">
        <div><dt>{{ t('billing.reconcile.last') }}</dt><dd>{{ formatDate(data?.connection.lastReconciledAt) }}</dd></div>
        <div><dt>{{ t('billing.reconcile.last_webhook') }}</dt><dd>{{ formatDate(data?.connection.webhookLastEventAt) }}</dd></div>
      </dl>
      <Button variant="primary" :icon="GitCompareArrows" :busy="busy" @click="start">{{ t('billing.reconcile.start') }}</Button>
    </Card>
  </div>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); max-width: 46rem; }
.facts { display: grid; gap: var(--sp-2); margin: var(--sp-4) 0; }
.facts div { display: flex; justify-content: space-between; gap: var(--sp-3); }
.facts dt { color: var(--text-2); } .facts dd { margin: 0; font-weight: 600; }
</style>
