<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RefreshCw, Save } from 'lucide-vue-next'
import { api, unwrap, useLoad, errorMessage } from '@/composables/useApi'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { formatMoney } from '@/utils/money'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Plan <-> provider price. Only plans with an `ok` price can be bought; prices live at the provider, the panel stores references. */
const { t } = useI18n()
const { push } = useToasts()
const { run } = useJobAction()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/billing/prices')))

type Edit = { month: { id: string; trial: string; amount: string }; year: { id: string; trial: string; amount: string } }
const edits = reactive<Record<string, Edit>>({})
const errors = reactive<Record<string, string>>({})
const busy = ref('')
const syncing = ref(false)
const TONES: Record<string, Tone> = { ok: 'ok', missing: 'neutral', archived: 'warn', currency_mismatch: 'danger', not_recurring: 'danger' }

watch(data, (d) => {
  for (const m of d?.items ?? []) {
    const pick = (i: 'month' | 'year') => { const p = m.prices.find((x) => x.interval === i); return { id: p?.providerPriceId ?? '', trial: String(p?.trialDays ?? 0), amount: '' } }
    edits[m.planId] = { month: pick('month'), year: pick('year') }
  }
}, { immediate: true })

/** "19,90" or "19.90" to 1990 (smallest unit) */
const toMinor = (v: string) => Math.round(Number(v.replace(',', '.')) * 100)
const priceOf = (m: S['BillingPriceMapping'], i: string) => m.prices.find((p) => p.interval === i)

async function save(m: S['BillingPriceMapping']) {
  busy.value = m.planId
  errors[m.planId] = ''
  const e = edits[m.planId]
  // an entered price id is linked; without one, an amount creates product and price at the provider (amount in major units, e.g. 19.00)
  const prices = (['month', 'year'] as const).filter((i) => e[i].id.trim() || e[i].amount.trim()).map((i) => ({
    interval: i, trialDays: Number(e[i].trial) || 0,
    ...(e[i].id.trim() ? { providerPriceId: e[i].id.trim() } : { amount: toMinor(e[i].amount) }),
  }))
  try {
    await unwrap(api.PUT('/system/billing/prices/{planId}', { params: { path: { planId: m.planId } }, body: { prices } }))
    push(t('billing.prices.saved'))
    await reload()
  } catch (err) { errors[m.planId] = errorMessage(err) } finally { busy.value = '' }
}

async function sync() {
  syncing.value = true
  await run(() => unwrap(api.POST('/system/billing/prices/sync')), t('billing.prices.synced'), () => reload())
  syncing.value = false
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <div v-if="data" class="stack">
      <StepIntro :what="t('billing.prices.what')" :next="t('billing.prices.next')" />
      <div><Button :icon="RefreshCw" :busy="syncing" @click="sync">{{ t('billing.prices.sync') }}</Button></div>
      <Card v-for="m in data.items" :key="m.planId" :title="m.planName">
        <div v-if="edits[m.planId]" class="cols">
          <section v-for="i in (['month', 'year'] as const)" :key="i" class="col">
            <h3>{{ t(`billing.interval.${i}`) }}</h3>
            <TextField
              v-model="edits[m.planId][i].id" mono :label="t('billing.prices.price_id')" :hint="t('billing.prices.price_id_hint')" :help="t('billing.prices.price_id_help')" :example="t('billing.prices.price_id_example')"
            />
            <TextField
              v-if="!edits[m.planId][i].id" v-model="edits[m.planId][i].amount" :label="t('billing.prices.amount')" :hint="t('billing.prices.amount_hint')" :help="t('billing.prices.amount_help')" :example="t('billing.prices.amount_example')"
            />
            <TextField
              v-model="edits[m.planId][i].trial" type="number" :min="0" :max="90" :label="t('billing.prices.trial_days')" :hint="t('billing.prices.trial_days_hint')" :help="t('billing.prices.trial_days_help')" :example="t('billing.prices.trial_days_example')"
            />
            <p v-if="priceOf(m, i)" class="small">
              <Badge :tone="TONES[priceOf(m, i)!.status]">{{ t(`billing.price_status.${priceOf(m, i)!.status}`) }}</Badge>
              <span class="muted"> {{ formatMoney(priceOf(m, i)!.amount ?? null, priceOf(m, i)!.currency) }} · {{ t('billing.prices.synced_at', { date: formatDate(priceOf(m, i)!.syncedAt) }) }}</span>
            </p>
          </section>
        </div>
        <p v-if="errors[m.planId]" class="err" role="alert">{{ errors[m.planId] }}</p>
        <div class="act"><Button variant="primary" size="s" :icon="Save" :busy="busy === m.planId" @click="save(m)">{{ t('common.save') }}</Button></div>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); max-width: 56rem; }
.cols { display: grid; gap: var(--sp-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); }
.col { display: grid; gap: var(--sp-2); align-content: start; }
.col h3 { font-size: var(--fs); }
.col p { margin: 0; display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.act { margin-top: var(--sp-3); }
</style>
