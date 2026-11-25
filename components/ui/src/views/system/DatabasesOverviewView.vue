<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Database, DatabaseZap, HardDrive, LayoutGrid } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatMB } from '@/utils/databases'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import DatabaseAdminRowButton from '@/components/domain/DatabaseAdminRowButton.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StatTile from '@/components/ui/StatTile.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Operator overview: every database service across subscriptions with engine, version and size. The browser tool (phpMyAdmin / Adminer) opens per row; for customer data it needs a support grant. */
const { t, locale } = useI18n()
const filters = ref<Record<string, string>>({ status: '' })
const subscriptions = ref(new Map<string, string>())
const stats = ref<{ count: number; sizeMB: number; engines: Record<string, number> } | null>(null)

const table = useTable<S['Service']>(async (p) => {
  const res = await unwrap(api.GET('/services', { params: { query: query({ ...p, kind: 'database' }) } }))
  void names(res.items)
  return res
}, { sort: 'name', filters })

const columns = computed(() => [
  { key: 'name', label: t('dbops.col.name'), sortable: true },
  { key: 'engine', label: t('dbops.col.engine'), hideSmall: true },
  { key: 'sizeMB', label: t('dbops.col.size') },
  { key: 'status', label: t('dbops.col.status'), sortable: true },
  { key: 'place', label: t('dbops.col.place'), hideSmall: true },
  { key: 'actions', label: '', align: 'end' as const },
])
const statusOptions = computed(() => ['online', 'stopped', 'error', 'provisioning', 'deploying'].map((v) => ({ value: v, label: t(`dbops.status.${v}`) })))

async function names(items: S['Service'][]) {
  const missing = [...new Set(items.map((s) => s.subscriptionId))].filter((id) => !subscriptions.value.has(id))
  if (!missing.length) return
  try {
    const subs = (await unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100 }) } }))).items
    subscriptions.value = new Map([...subscriptions.value, ...subs.map((s) => [s.id, `${s.customerName ?? ''} · ${s.name}`] as const)])
  } catch { /* the ids are shown instead */ }
}
async function loadStats() {
  try {
    const all = (await unwrap(api.GET('/services', { params: { query: query({ kind: 'database', perPage: 100 }) } })))
    const engines: Record<string, number> = {}
    for (const s of all.items) if (s.database) engines[s.database.engine] = (engines[s.database.engine] ?? 0) + 1
    stats.value = { count: all.total, sizeMB: all.items.reduce((n, s) => n + (s.database?.sizeMB ?? 0), 0), engines }
  } catch { stats.value = null }
}
onMounted(loadStats)
const place = (s: S['Service']) => subscriptions.value.get(s.subscriptionId) ?? s.subscriptionId
const engineLabel = (s: S['Service']) => (s.database ? `${t(`dbops.engine.${s.database.engine}`)} ${s.database.version}` : '–')
</script>

<template>
  <PageHeader :title="t('dbops.title')" :subtitle="t('dbops.subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
  </PageHeader>
  <StepIntro :what="t('dbops.intro')" :next="t('dbops.intro_next')" class="gap" />

  <div v-if="stats" class="tiles">
    <StatTile :label="t('dbops.tile.count')" :value="stats.count" :icon="Database" />
    <StatTile :label="t('dbops.tile.size')" :value="formatMB(stats.sizeMB, locale)" :icon="HardDrive" :note="t('dbops.tile.size_note')" />
    <StatTile v-for="(n, engine) in stats.engines" :key="engine" :label="t(`dbops.engine.${engine}`)" :value="n" :icon="DatabaseZap" />
  </div>

  <ListView
    :table="table" :columns="columns" :row-key="(s) => s.id" :caption="t('dbops.title')" :empty-title="t('dbops.empty')" :empty-text="t('dbops.empty_hint')" :empty-icon="Database" :filtered="!!filters.status"
    :row-to="(s) => `/services/${s.id}`"
  >
    <template #filters>
      <SelectField v-model="filters.status" class="flt" :label="t('dbops.filter.status')" :empty="t('common.all')" :options="statusOptions" />
    </template>
    <template #cell-name="{ row }"><strong>{{ row.name }}</strong></template>
    <template #cell-engine="{ row }">{{ engineLabel(row) }}</template>
    <template #cell-sizeMB="{ row }">{{ row.database?.sizeMB == null ? t('dbops.size_unknown') : formatMB(row.database.sizeMB, locale) }}</template>
    <template #cell-status="{ row }"><StatusBadge kind="service" :value="row.status" /></template>
    <template #cell-place="{ row }"><span class="small">{{ place(row) }}</span></template>
    <template #cell-actions="{ row }">
      <DatabaseAdminRowButton v-if="row.database" :service-id="row.id" :engine="row.database.engine" />
      <Badge v-else>{{ t('dbops.not_ready') }}</Badge>
    </template>
  </ListView>
</template>

<style scoped>
.gap { margin-bottom: var(--sp-4); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); gap: var(--sp-3); margin-bottom: var(--sp-4); }
</style>
