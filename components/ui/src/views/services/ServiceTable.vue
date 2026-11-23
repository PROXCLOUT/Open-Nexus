<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Boxes, Plus, Play, Square, RotateCw, Globe, Database, GitBranch, LayoutGrid, ExternalLink } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useJobAction } from '@/composables/useJobAction'
import { allServices, pageOf, type ServiceRow } from '@/api/lists'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { Service } from '@/api/types'

/** Services of one subscription (server paging) or across all visible subscriptions (client side, see api/lists.ts). */
const props = defineProps<{ subscriptionId?: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { run } = useJobAction()

const filters = ref<Record<string, string>>({ kind: '', status: '' })
const table = useTable<ServiceRow>(async (p) => {
  if (props.subscriptionId) {
    const res = await unwrap(api.GET('/subscriptions/{subscriptionId}/services', { params: { path: { subscriptionId: props.subscriptionId }, query: query(p) } }))
    return { ...res, items: res.items.map((s) => ({ ...s, subscriptionName: '' })) }
  }
  let rows = await allServices()
  if (p.kind) rows = rows.filter((r) => r.kind === p.kind)
  if (p.status) rows = rows.filter((r) => r.status === p.status)
  return pageOf(rows, p, ['name', 'subscriptionName', 'url'])
}, { sort: 'name', filters })

const columns = computed(() => [
  { key: 'name', label: t('services.name'), sortable: true },
  ...(!props.subscriptionId ? [{ key: 'subscriptionName', label: t('services.subscription'), hideSmall: true, sortable: true }] : []),
  { key: 'kind', label: t('services.kind'), hideSmall: true },
  { key: 'status', label: t('common.status'), sortable: true },
  ...(can('service.control') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])
const kindIcon = { website: Globe, app: GitBranch, database: Database, catalog: LayoutGrid } as const
const kinds = ['website', 'app', 'database', 'catalog']
const statuses = ['provisioning', 'online', 'deploying', 'stopped', 'error']
const newTo = computed(() => (props.subscriptionId ? `/services/new?subscription=${props.subscriptionId}` : '/services/new'))

function control(s: Service, action: 'start' | 'stop' | 'restart') {
  const paths = { start: '/services/{serviceId}/start', stop: '/services/{serviceId}/stop', restart: '/services/{serviceId}/restart' } as const
  void run(() => unwrap(api.POST(paths[action], { params: { path: { serviceId: s.id } } })), t(`services.done_${action}`), () => table.reload())
}
function url(u?: string | null) { return u && /^https?:\/\//.test(u) ? u : undefined }
defineExpose({ reload: () => table.reload() })
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(s) => s.id" :caption="t('services.title')" :empty-title="simple ? t('services.empty.simple') : t('services.empty')" :empty-text="simple ? t('services.empty_hint.simple') : t('services.empty_hint')" :empty-icon="Boxes" :filtered="!!filters.kind || !!filters.status">
    <template #filters>
      <SelectField v-model="filters.kind" class="flt" :label="t('services.kind')" :empty="t('common.all')" :options="kinds.map((k) => ({ value: k, label: t(`services.kind_${k}`) }))" />
      <SelectField v-model="filters.status" class="flt" :label="t('common.status')" :empty="t('common.all')" :options="statuses.map((k) => ({ value: k, label: t(`status.service.${k}`) }))" />
    </template>
    <template v-if="can('service.manage')" #actions><Button variant="primary" :icon="Plus" :to="newTo">{{ t('services.new') }}</Button></template>
    <template v-if="can('service.manage')" #empty-action><Button variant="primary" :icon="Plus" :to="newTo">{{ t('services.new') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s">
        <RouterLink :to="`/services/${row.id}`" class="entity-link">{{ row.name }}</RouterLink>
        <a v-if="url(row.url)" :href="url(row.url)" target="_blank" rel="noopener noreferrer" class="small ext">{{ row.url }} <ExternalLink :size="12" aria-hidden="true" /></a>
      </div>
    </template>
    <template #cell-subscriptionName="{ row }"><RouterLink :to="`/subscriptions/${row.subscriptionId}`">{{ row.subscriptionName }}</RouterLink></template>
    <template #cell-kind="{ row }"><span class="row kind"><component :is="kindIcon[row.kind]" :size="16" aria-hidden="true" />{{ t(`services.kind_${row.kind}`) }}</span></template>
    <template #cell-status="{ row }"><StatusBadge kind="service" :value="row.status" /></template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button v-if="row.status === 'stopped'" size="s" variant="ghost" :icon="Play" @click="control(row, 'start')">{{ t('services.start') }}</Button>
        <template v-else-if="row.status === 'online' || row.status === 'error'">
          <Button size="s" variant="ghost" :icon="RotateCw" @click="control(row, 'restart')">{{ t('services.restart') }}</Button>
          <Button size="s" variant="ghost" :icon="Square" @click="control(row, 'stop')">{{ t('services.stop') }}</Button>
        </template>
      </div>
    </template>
  </ListView>
</template>

<style scoped>
.flt { min-width: 9rem; }
.kind { gap: var(--sp-2); flex-wrap: nowrap; }
.ext { color: var(--text-2); display: inline-flex; gap: 0.2rem; align-items: center; overflow-wrap: anywhere; }
</style>
