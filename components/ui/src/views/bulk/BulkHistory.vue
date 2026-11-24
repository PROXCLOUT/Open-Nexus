<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ListChecks } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { usePolling } from '@/composables/usePolling'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import type { BulkOperation } from '@/composables/useBulk'

/** History of bulk actions (no page header: embedded as a tab of the log). */
const { t } = useI18n()
const filters = ref<Record<string, string>>({ status: '', resource: '' })
const table = useTable<BulkOperation>((p) => unwrap(api.GET('/bulk/operations', { params: { query: query(p) } })), { sort: '-createdAt', filters })
usePolling(() => { if (table.items.value.some((o) => o.status === 'queued' || o.status === 'running')) return table.reload() }, 5000)

const columns = computed(() => [
  { key: 'action', label: t('bulk.col.action') },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'totals', label: t('bulk.col.items'), hideSmall: true },
  { key: 'initiatedBy', label: t('bulk.col.by'), hideSmall: true },
  { key: 'createdAt', label: t('bulk.col.started'), sortable: true },
])
const TONES: Record<string, Tone> = { queued: 'neutral', running: 'info', succeeded: 'ok', partial: 'warn', failed: 'danger', canceled: 'neutral' }
const statuses = ['queued', 'running', 'succeeded', 'partial', 'failed', 'canceled']
const resources = ['subscriptions', 'services', 'domains', 'customers', 'software']
const label = (o: BulkOperation) => t(`bulk.action.${o.resource}.${o.action}`)
</script>

<template>
  <ListView
    :table="table" :columns="columns" :row-key="(o) => o.id" :caption="t('bulk.history.title')" :empty-title="t('bulk.history.empty')" :empty-text="t('bulk.history.empty_hint')"
    :empty-icon="ListChecks" :row-to="(o) => `/bulk/${o.id}`" :filtered="!!filters.status || !!filters.resource" :searchable="false"
  >
    <template #filters>
      <FilterChips v-model="filters.status" :label="t('common.status')" :options="statuses.map((s) => ({ value: s, label: t(`bulk.status.${s}`) }))" />
      <SelectField v-model="filters.resource" :label="t('bulk.col.resource')" :empty="t('bulk.history.all')" :options="resources.map((s) => ({ value: s, label: t(`bulk.resource.${s}`) }))" />
    </template>
    <template #cell-action="{ row }">
      <RouterLink :to="`/bulk/${row.id}`"><strong>{{ label(row) }}</strong></RouterLink>
      <span class="muted small block">{{ t(`bulk.resource.${row.resource}`) }}</span>
    </template>
    <template #cell-status="{ row }"><Badge :tone="TONES[row.status]">{{ t(`bulk.status.${row.status}`) }}</Badge></template>
    <template #cell-totals="{ row }">{{ t('bulk.history.totals', { succeeded: row.totals.succeeded, failed: row.totals.failed, total: row.totals.total }) }}</template>
    <template #cell-initiatedBy="{ row }">{{ row.initiatedBy?.name ?? '–' }}</template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
  </ListView>
</template>

<style scoped>
.block { display: block; }
</style>
