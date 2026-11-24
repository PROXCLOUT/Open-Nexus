<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { BarChart3, MessageSquare, ArrowDownToLine, ArrowUpFromLine, Coins } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { formatCount } from '@/utils/format'
import { formatEuro, groupUsage } from '@/utils/aiusage'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import StatTile from '@/components/ui/StatTile.vue'
import SelectField from '@/components/ui/SelectField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import UsageBars, { type UsageRow } from '@/components/ui/UsageBars.vue'

/** Operator usage overview: totals, tokens per model and per customer (stacked bars: tokens in / out) for a month. */
const { t, locale } = useI18n()

const months = Array.from({ length: 6 }, (_, i) => {
  const d = new Date()
  d.setDate(1)
  d.setMonth(d.getMonth() - i)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
})
const month = ref(months[0])
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/ai/usage', { params: { query: query({ month: month.value, perPage: 100 }) } })))

const modelNames = ref(new Map<string, string>())
const customerNames = ref(new Map<string, string>())
onMounted(async () => {
  try {
    modelNames.value = new Map((await unwrap(api.GET('/system/ai/models', { params: { query: query({ perPage: 100 }) } }))).items.map((m) => [m.id, m.displayName]))
    customerNames.value = new Map((await unwrap(api.GET('/customers', { params: { query: query({ perPage: 100 }) } }))).items.map((c) => [c.id, c.name]))
  } catch { /* ids are shown instead of names */ }
})

const bars = (rows: ReturnType<typeof groupUsage>): UsageRow[] => rows.map((g) => ({ id: g.id, label: g.label, a: g.a, b: g.b, extra: t('ai.usage.cost_of', { cost: formatEuro(g.cost, locale.value) }) }))
const byModel = computed(() => bars(groupUsage(data.value?.items ?? [], (r) => r.modelId, (id) => modelNames.value.get(id))))
const byCustomer = computed(() => bars(groupUsage(data.value?.items ?? [], (r) => r.customerId, (id) => (id === 'platform' ? t('ai.usage.platform') : customerNames.value.get(id)))))
</script>

<template>
  <div class="stack">
    <SelectField v-model="month" class="pick" :label="t('ai.usage.month')" :options="months.map((m) => ({ value: m, label: m }))" @update:model-value="reload()" />
    <LoadState :loading="loading" :error="error" :ready="!!data" :lines="6" @retry="reload">
      <div v-if="data" class="stack">
        <div class="grid">
          <StatTile :label="t('ai.usage.requests')" :value="formatCount(data.totals.requests)" :icon="MessageSquare" />
          <StatTile :label="t('ai.usage.tokens_in')" :value="formatCount(data.totals.tokensIn)" :icon="ArrowDownToLine" />
          <StatTile :label="t('ai.usage.tokens_out')" :value="formatCount(data.totals.tokensOut)" :icon="ArrowUpFromLine" />
          <StatTile :label="t('ai.usage.cost')" :value="formatEuro(data.totals.costEur, locale)" :icon="Coins" :note="t('ai.usage.cost_hint')" />
        </div>
        <EmptyState v-if="!data.items.length" :icon="BarChart3" :title="t('ai.usage.empty')" :text="t('ai.usage.empty_hint')" />
        <div v-else class="cols-2">
          <Card :title="t('ai.usage.by_model')"><UsageBars :rows="byModel" :a-label="t('ai.usage.tokens_in')" :b-label="t('ai.usage.tokens_out')" :label="t('ai.usage.by_model')" /></Card>
          <Card :title="t('ai.usage.by_customer')"><UsageBars :rows="byCustomer" :a-label="t('ai.usage.tokens_in')" :b-label="t('ai.usage.tokens_out')" :label="t('ai.usage.by_customer')" /></Card>
        </div>
      </div>
    </LoadState>
  </div>
</template>

<style scoped>
.pick { max-width: 14rem; }
</style>
