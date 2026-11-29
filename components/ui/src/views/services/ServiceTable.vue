<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Boxes, CornerDownRight, Plus, Play, Square, RotateCw, Globe, Database, GitBranch, LayoutGrid, ExternalLink } from 'lucide-vue-next'
import { api, unwrap } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useJobAction } from '@/composables/useJobAction'
import { allSubscriptions, listServices, type ServiceRow } from '@/api/lists'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import { groupByStack } from './serviceSections'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import BulkBar from '@/components/domain/BulkBar.vue'
import DatabaseAdminRowButton from '@/components/domain/DatabaseAdminRowButton.vue'
import { canOpenDbAdmin } from '@/utils/dbadmin'
import { useSelection } from '@/composables/useSelection'
import { availableActions } from '@/views/bulk/actions'
import { canBulkDelete } from '@/views/bulk/deleteKinds'
import type { Service } from '@/api/types'

/** Services via `GET /services`, optionally narrowed to a subscription, project or environment (server paging and filters). */
const props = defineProps<{ subscriptionId?: string; projectId?: string; environmentId?: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { run } = useJobAction()

const filters = ref<Record<string, string>>({ kind: '', status: '' })
const subNames = ref(new Map<string, string>())
if (!props.subscriptionId) void allSubscriptions().then((l) => { subNames.value = new Map(l.map((s) => [s.id, s.name])) }).catch(() => undefined)
const table = useTable<ServiceRow>((p) => listServices({ ...p, subscriptionId: props.subscriptionId, projectId: props.projectId, environmentId: props.environmentId }), { sort: 'name', filters })

// Members of a stack (website, database) sit directly under their app ("KIWI") with a badge: the person sees ONE application, not three services
const appNames = computed(() => new Map(table.items.value.filter((r) => r.stack?.role === 'app').map((r) => [r.id, r.name])))
watch(table.items, (items) => {
  const grouped = groupByStack(items)
  if (grouped.some((r, i) => r !== items[i])) table.items.value = grouped
})
const memberOf = (r: ServiceRow) => (r.stack && r.stack.role !== 'app' ? (appNames.value.get(r.stack.appServiceId) ?? '') : null)

// Bulk actions: checkbox column + action bar (preview per item, confirm with planHash).
const selection = useSelection<ServiceRow>((r) => r.id, table.items, table.total)
const bulkOn = computed(() => availableActions('services', can).length > 0 || canBulkDelete('service', can))
const bulkFilter = computed(() => ({ ...filters.value, subscriptionId: props.subscriptionId, projectId: props.projectId, environmentId: props.environmentId, q: table.q.value }))

const columns = computed(() => [
  { key: 'name', label: t('services.name'), sortable: true },
  ...(!props.subscriptionId && !props.projectId && !props.environmentId ? [{ key: 'subscriptionId', label: t('services.subscription'), hideSmall: true, sortable: false }] : []),
  { key: 'kind', label: t('services.kind'), hideSmall: true },
  { key: 'status', label: t('common.status'), sortable: true },
  ...(can('service.control') || can('database.admin') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])
const kindIcon = { website: Globe, app: GitBranch, database: Database, catalog: LayoutGrid } as const
const kinds = ['website', 'app', 'database', 'catalog']
const statuses = ['provisioning', 'online', 'deploying', 'stopped', 'error']
const newTo = computed(() => {
  const q = props.environmentId ? `environment=${props.environmentId}` : props.subscriptionId ? `subscription=${props.subscriptionId}` : ''
  return q ? `/services/new?${q}` : '/services/new'
})

function control(s: Service, action: 'start' | 'stop' | 'restart') {
  const paths = { start: '/services/{serviceId}/start', stop: '/services/{serviceId}/stop', restart: '/services/{serviceId}/restart' } as const
  void run(() => unwrap(api.POST(paths[action], { params: { path: { serviceId: s.id } } })), t(`services.done_${action}`), () => table.reload())
}
function url(u?: string | null) { return u && /^https?:\/\//.test(u) ? u : undefined }
defineExpose({ reload: () => table.reload() })
</script>

<template>
  <BulkBar v-if="bulkOn" resource="services" delete-kind="service" :selection="selection" :total="table.total.value" :filter="bulkFilter" @done="table.reload()" />
  <ListView :selection="bulkOn ? selection : undefined" :row-to="(r) => `/services/${r.id}`" :table="table" :columns="columns" :row-key="(s) => s.id" :caption="t('services.title')" :empty-title="simple ? t('services.empty.simple') : t('services.empty')" :empty-text="simple ? t('services.empty_hint.simple') : t('services.empty_hint')" :empty-icon="Boxes" :filtered="!!filters.kind || !!filters.status">
    <template #filters>
      <SelectField v-model="filters.kind" class="flt" :label="t('services.kind')" :empty="t('common.all')" :options="kinds.map((k) => ({ value: k, label: t(`services.kind_${k}`) }))" />
      <SelectField v-model="filters.status" class="flt" :label="t('common.status')" :empty="t('common.all')" :options="statuses.map((k) => ({ value: k, label: t(`status.service.${k}`) }))" />
    </template>
    <template v-if="can('service.manage')" #actions><Button variant="primary" :icon="Plus" :to="newTo">{{ t('services.new') }}</Button></template>
    <template v-if="can('service.manage')" #empty-action><Button variant="primary" :icon="Plus" :to="newTo">{{ t('services.new') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s" :class="{ member: row.stack && row.stack.role !== 'app' }">
        <span class="row name">
          <CornerDownRight v-if="row.stack && row.stack.role !== 'app'" :size="14" class="faint" aria-hidden="true" />
          <RouterLink :to="`/services/${row.id}`" class="entity-link">{{ row.name }}</RouterLink>
          <Badge v-if="row.stack?.role === 'app'" tone="info" data-test="stack-app-badge">{{ t('services.stack.app_badge') }}</Badge>
          <Badge v-else-if="row.stack" data-test="stack-member-badge">{{ memberOf(row) ? t('services.stack.member_of', { app: memberOf(row) }) : t('services.stack.member_of_generic') }}</Badge>
          <Badge v-if="row.storeUpdate?.updateAvailable && !row.storeUpdate.replacedBy" tone="info" data-test="store-update-badge">{{ t('storeupdate.badge_short', { to: row.storeUpdate.latestVersion ?? '' }) }}</Badge>
        </span>
        <a v-if="url(row.url)" :href="url(row.url)" target="_blank" rel="noopener noreferrer" class="small ext">{{ row.url }} <ExternalLink :size="12" aria-hidden="true" /></a>
        <span v-if="row.internalUrl && can('node.manage')" class="small faint">{{ t('services.address_internal') }}: {{ row.internalUrl.replace(/^https?:\/\//, '') }}</span>
      </div>
    </template>
    <template #cell-subscriptionId="{ row }"><RouterLink :to="`/subscriptions/${row.subscriptionId}`">{{ subNames.get(row.subscriptionId) ?? t('services.subscription') }}</RouterLink></template>
    <template #cell-kind="{ row }"><span class="row kind"><component :is="kindIcon[row.kind]" :size="16" aria-hidden="true" />{{ t(`services.kind_${row.kind}`) }}</span></template>
    <template #cell-status="{ row }"><StatusBadge kind="service" :value="row.status" /></template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <DatabaseAdminRowButton v-if="canOpenDbAdmin({ kind: row.kind, status: row.status, engine: row.database?.engine, allowed: can('database.admin') })" :service-id="row.id" :engine="row.database!.engine" />
        <template v-if="can('service.control') && !(row.kind === 'catalog' && (row.catalog?.catalogId ?? '').startsWith('local.'))">
        <Button v-if="row.status === 'stopped'" size="s" variant="ghost" :icon="Play" @click="control(row, 'start')">{{ t('services.start') }}</Button>
        <template v-else-if="row.status === 'online' || row.status === 'error'">
          <Button size="s" variant="ghost" :icon="RotateCw" @click="control(row, 'restart')">{{ t('services.restart') }}</Button>
          <Button size="s" variant="ghost" :icon="Square" @click="control(row, 'stop')">{{ t('services.stop') }}</Button>
        </template>
        </template>
      </div>
    </template>
  </ListView>
</template>

<style scoped>
.flt { min-width: 9rem; }
.member { padding-inline-start: var(--sp-4); }
.name { gap: var(--sp-2); flex-wrap: wrap; }
.kind { gap: var(--sp-2); flex-wrap: nowrap; }
.ext { color: var(--text-2); display: inline-flex; gap: 0.2rem; align-items: center; overflow-wrap: anywhere; }
</style>
