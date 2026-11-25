<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, query } from '@/composables/useApi'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import { parseAmount, PRICE_INTERVALS, type Draft } from '@/components/store/storeAdmin'

/**
 * Tab "Preis & Freischaltung": free or paid, the price and who gets a paid entry for free (everyone, service plans, customers, subscriptions).
 * Not versioned: changes apply at once. Operators always install for free; billing (Stripe) collects the price from everyone else.
 */
const draft = defineModel<Draft>({ required: true })
const { t } = useI18n()

interface Choice { id: string; name: string }
const plans = ref<Choice[]>([])
const customers = ref<Choice[]>([])
const subscriptions = ref<Choice[]>([])
const load = (promise: Promise<{ items: Choice[] }>, into: typeof plans) => { void promise.then((r) => { into.value = r.items }).catch(() => { /* the choice stays empty */ }) }
load(unwrap(api.GET('/plans', { params: { query: query({ perPage: 100, sort: 'name' }) } })), plans)
load(unwrap(api.GET('/customers', { params: { query: query({ perPage: 100, sort: 'name' }) } })), customers)
load(unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, sort: 'name' }) } })), subscriptions)

const p = computed(() => draft.value.pricing)
const paid = computed(() => p.value.type === 'paid')
const amountError = computed(() => (paid.value && p.value.amount !== '' && parseAmount(p.value.amount) === null ? t('storeadmin.pricing.amount_invalid') : undefined))
const currencyError = computed(() => (paid.value && !/^[a-z]{3}$/.test(p.value.currency) ? t('storeadmin.pricing.currency_invalid') : undefined))

const groups = computed(() => [
  { key: 'planIds' as const, label: t('storeadmin.pricing.plans'), hint: t('storeadmin.pricing.plans_hint'), none: t('storeadmin.pricing.plans_none'), items: plans.value },
  { key: 'customerIds' as const, label: t('storeadmin.pricing.customers'), hint: t('storeadmin.pricing.customers_hint'), none: t('storeadmin.pricing.customers_none'), items: customers.value },
  { key: 'subscriptionIds' as const, label: t('storeadmin.pricing.subscriptions'), hint: t('storeadmin.pricing.subscriptions_hint'), none: t('storeadmin.pricing.subscriptions_none'), items: subscriptions.value },
])
function toggle(key: 'planIds' | 'customerIds' | 'subscriptionIds', id: string) {
  const ids = p.value[key]
  const i = ids.indexOf(id)
  i >= 0 ? ids.splice(i, 1) : ids.push(id)
}
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('storeadmin.pricing.intro') }}</p>
    <SelectField
      v-model="p.type" required :label="t('storeadmin.pricing.type')" :hint="t('storeadmin.pricing.type_hint')" :help="t('storeadmin.pricing.type_help')"
      :example="t('storeadmin.pricing.type.paid')" :options="(['free', 'paid'] as const).map((v) => ({ value: v, label: t(`storeadmin.pricing.type.${v}`) }))"
    />
    <template v-if="paid">
      <div class="form-row">
        <TextField
          v-model="p.amount" required inputmode="decimal" :label="t('storeadmin.pricing.amount')" :hint="t('storeadmin.pricing.amount_hint')" :help="t('storeadmin.pricing.amount_help')"
          :example="t('storeadmin.pricing.amount_example')" :error="amountError"
        />
        <TextField
          v-model="p.currency" required mono :label="t('storeadmin.pricing.currency')" :hint="t('storeadmin.pricing.currency_hint')" :help="t('storeadmin.pricing.currency_help')"
          :example="t('storeadmin.pricing.currency_example')" :error="currencyError"
        />
        <SelectField
          v-model="p.interval" required :label="t('storeadmin.pricing.interval')" :hint="t('storeadmin.pricing.interval_hint')" :help="t('storeadmin.pricing.interval_help')"
          :example="t('storeadmin.pricing.interval.monthly')" :options="PRICE_INTERVALS.map((v) => ({ value: v, label: t(`storeadmin.pricing.interval.${v}`) }))"
        />
      </div>
      <TextField
        v-model="p.providerPriceId" mono :label="t('storeadmin.pricing.price_id')" :hint="t('storeadmin.pricing.price_id_hint')" :help="t('storeadmin.pricing.price_id_help')"
        :example="t('storeadmin.pricing.price_id_example')"
      />

      <section class="stack-s">
        <h3>{{ t('storeadmin.pricing.free_for') }}</h3>
        <p class="muted small">{{ t('storeadmin.pricing.free_for_hint') }}</p>
        <Switch v-model="p.everyone" :label="t('storeadmin.pricing.everyone')" :hint="t('storeadmin.pricing.everyone_hint')" :help="t('storeadmin.pricing.everyone_help')" />
        <fieldset v-for="g in groups" :key="g.key" class="group" :disabled="p.everyone">
          <legend>{{ g.label }}</legend>
          <p class="muted small">{{ g.hint }}</p>
          <label v-for="c in g.items" :key="c.id" class="row"><input type="checkbox" :checked="p[g.key].includes(c.id)" @change="toggle(g.key, c.id)" /> {{ c.name }}</label>
          <p v-if="!g.items.length" class="muted">{{ g.none }}</p>
        </fieldset>
      </section>
      <p class="muted small" role="note">{{ t('storeadmin.pricing.billing_note') }}</p>
    </template>
  </div>
</template>

<style scoped>
h3 { margin: 0; }
.group { border: 1px solid var(--border); border-radius: var(--radius-l); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-2); margin: 0; max-height: 18rem; overflow: auto; }
legend { font-weight: 600; padding: 0 var(--sp-2); }
.row { display: flex; gap: var(--sp-2); align-items: center; min-height: var(--touch); cursor: pointer; }
.row input { width: 1.25rem; height: 1.25rem; }
</style>
