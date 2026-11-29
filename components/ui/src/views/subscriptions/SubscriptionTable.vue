<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Package, Plus, PauseCircle, PlayCircle } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Meter from '@/components/ui/Meter.vue'
import SubscriptionCreateDialog from './SubscriptionCreateDialog.vue'
import BulkBar from '@/components/domain/BulkBar.vue'
import { useSelection } from '@/composables/useSelection'
import { availableActions } from '@/views/bulk/actions'
import { canBulkDelete } from '@/views/bulk/deleteKinds'
import type { Subscription } from '@/api/types'

/** Subscription list; `customerId` narrows it to one customer (customer detail tab). */
const props = defineProps<{ customerId?: string; openCreate?: boolean }>()
const { t } = useI18n()
const router = useRouter()
const { can, isOperator } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ status: '', customerId: props.customerId ?? '' })
const table = useTable<Subscription>((p) => unwrap(api.GET('/subscriptions', { params: { query: query(p) } })), { sort: 'name', filters })
watch(() => props.customerId, (id) => { filters.value = { ...filters.value, customerId: id ?? '' } })
const creating = ref(!!props.openCreate)

// Bulk actions: checkbox column + action bar (preview per item, confirm with planHash).
const selection = useSelection<Subscription>((r) => r.id, table.items, table.total)
const bulkOn = computed(() => availableActions('subscriptions', can).length > 0 || canBulkDelete('subscription', can))
const bulkFilter = computed(() => ({ ...filters.value, customerId: props.customerId, q: table.q.value }))

const columns = computed(() => [
  { key: 'name', label: t('subscriptions.name'), sortable: true },
  ...(isOperator.value && !props.customerId ? [{ key: 'customerName', label: t('subscriptions.customer'), hideSmall: true }] : []),
  { key: 'planName', label: t('subscriptions.plan'), hideSmall: true },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'usage', label: t('subscriptions.services_used'), hideSmall: true },
  { key: 'createdAt', label: t('common.created'), sortable: true, hideSmall: true },
  ...(can('subscription.suspend') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])
const statuses = ['provisioning', 'active', 'suspended', 'error', 'deleting']

function toggle(s: Subscription) {
  const suspend = s.status !== 'suspended'
  confirmPlan({
    title: suspend ? t('subscriptions.suspend_title', { name: s.name }) : t('subscriptions.resume_title', { name: s.name }),
    request: (confirm) => suspend
      ? api.POST('/subscriptions/{subscriptionId}/suspend', { params: { path: { subscriptionId: s.id } }, body: { confirm } })
      : api.POST('/subscriptions/{subscriptionId}/resume', { params: { path: { subscriptionId: s.id } }, body: { confirm } }),
    onDone: () => { push(suspend ? t('subscriptions.suspended') : t('subscriptions.resumed')); void table.reload() },
  })
}
function created(id: string) {
  creating.value = false
  push(t('subscriptions.created'))
  if (id) void router.push(`/subscriptions/${id}`)
  else void table.reload()
}
defineExpose({ reload: () => table.reload() })
</script>

<template>
  <BulkBar v-if="bulkOn" resource="subscriptions" delete-kind="subscription" :selection="selection" :total="table.total.value" :filter="bulkFilter" @done="table.reload()" />
  <ListView :selection="bulkOn ? selection : undefined" :row-to="(r) => `/subscriptions/${r.id}`" :table="table" :columns="columns" :row-key="(s) => s.id" :caption="t('subscriptions.title')" :empty-title="t('subscriptions.empty')" :empty-text="t('subscriptions.empty_hint')" :empty-icon="Package" :filtered="!!filters.status">
    <template #filters>
      <SelectField v-model="filters.status" class="flt" :label="t('common.status')" :empty="t('common.all')" :options="statuses.map((s) => ({ value: s, label: t(`status.subscription.${s}`) }))" />
    </template>
    <template v-if="can('subscription.create')" #actions><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('subscriptions.new') }}</Button></template>
    <template v-if="can('subscription.create')" #empty-action><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('subscriptions.new') }}</Button></template>
    <template #cell-name="{ row }"><RouterLink :to="`/subscriptions/${row.id}`" class="entity-link">{{ row.name }}</RouterLink></template>
    <template #cell-customerName="{ row }"><RouterLink v-if="row.customerName" :to="`/customers/${row.customerId}`">{{ row.customerName }}</RouterLink></template>
    <template #cell-status="{ row }"><StatusBadge kind="subscription" :value="row.status" /></template>
    <template #cell-usage="{ row }"><Meter :label="t('subscriptions.services_used')" :value="row.usage.services ?? 0" :max="row.limits.maxServices" /></template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt, 'short') }}</template>
    <template #cell-actions="{ row }">
      <Button size="s" variant="ghost" :icon="row.status === 'suspended' ? PlayCircle : PauseCircle" @click="toggle(row)">{{ row.status === 'suspended' ? t('subscriptions.resume') : t('subscriptions.suspend') }}</Button>
    </template>
  </ListView>
  <SubscriptionCreateDialog v-if="creating" :customer-id="customerId" @close="creating = false" @created="created" />
</template>

<style scoped>
.flt { min-width: 10rem; }
</style>
