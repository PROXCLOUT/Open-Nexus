<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Webhook } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Webhook log: event id, type, time, result. Only metadata, never the payload. */
const { t, te } = useI18n()
const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<S['BillingWebhookEvent']>((p) => unwrap(api.GET('/system/billing/webhook-events', { params: { query: query(p) } })), { sort: '-receivedAt', filters })
const TONES: Record<string, Tone> = { processed: 'ok', duplicate: 'neutral', ignored: 'neutral', failed: 'danger', out_of_order: 'warn' }
const columns = computed(() => [
  { key: 'type', label: t('billing.events.type') },
  { key: 'id', label: t('billing.events.id'), hideSmall: true },
  { key: 'receivedAt', label: t('billing.events.received'), sortable: true },
  { key: 'status', label: t('common.status') },
])
const statuses = ['processed', 'duplicate', 'ignored', 'failed', 'out_of_order']
</script>

<template>
  <ListView
    :table="table" :columns="columns" :row-key="(e) => e.id" :caption="t('billing.events.title')" :empty-title="t('billing.events.empty')" :empty-text="t('billing.events.empty_hint')" :empty-icon="Webhook"
    :filtered="!!filters.status" :searchable="false"
  >
    <template #filters>
      <SelectField v-model="filters.status" :label="t('common.status')" :empty="t('bulk.history.all')" :options="statuses.map((s) => ({ value: s, label: t(`billing.webhook_status.${s}`) }))" />
    </template>
    <template #cell-type="{ row }"><code>{{ row.type }}</code></template>
    <template #cell-id="{ row }"><code class="small">{{ row.id }}</code></template>
    <template #cell-receivedAt="{ row }">{{ formatDate(row.receivedAt) }}</template>
    <template #cell-status="{ row }">
      <Badge :tone="TONES[row.status]">{{ t(`billing.webhook_status.${row.status}`) }}</Badge>
      <span v-if="row.error" class="err small block">{{ te(row.error.code ?? '') ? t(row.error.code ?? '') : row.error.code }}</span>
    </template>
  </ListView>
</template>

<style scoped>
.block { display: block; }
</style>
