<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Users, Plus, PauseCircle, PlayCircle } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import PageHeader from '@/components/domain/PageHeader.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import ImpersonateButton from '@/components/domain/ImpersonateButton.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import CustomerFormDialog from './CustomerFormDialog.vue'
import BulkBar from '@/components/domain/BulkBar.vue'
import { useSelection } from '@/composables/useSelection'
import { availableActions } from '@/views/bulk/actions'
import { canBulkDelete } from '@/views/bulk/deleteKinds'
import type { Customer } from '@/api/types'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<Customer>((p) => unwrap(api.GET('/customers', { params: { query: query(p) } })), { sort: 'name', filters })
const creating = ref(route.query.new === '1')

// Bulk actions: checkbox column + action bar (preview per item, confirm with planHash).
const selection = useSelection<Customer>((r) => r.id, table.items, table.total)
const bulkOn = computed(() => availableActions('customers', can).length > 0 || canBulkDelete('customer', can))
const bulkFilter = computed(() => ({ ...filters.value, q: table.q.value }))

// Optional columns (country, VAT ID): hidden by default, the choice is remembered per browser
const TAX_KEY = 'nexus.customers.taxColumns'
const readTax = () => { try { return localStorage.getItem(TAX_KEY) === '1' } catch { return false } }
const showTax = ref(readTax())
watch(showTax, (v) => { try { localStorage.setItem(TAX_KEY, v ? '1' : '0') } catch { /* private window: stays for this visit */ } })

const columns = computed(() => [
  { key: 'name', label: t('customers.name'), sortable: true },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'contactEmail', label: t('customers.contact_email'), hideSmall: true },
  ...(showTax.value ? [{ key: 'country', label: t('customers.country'), hideSmall: true }, { key: 'vatId', label: t('customers.vat_id'), hideSmall: true }] : []),
  { key: 'summary', label: t('customers.in_use'), hideSmall: true },
  { key: 'createdAt', label: t('common.created'), sortable: true, hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

function toggle(c: Customer) {
  const suspend = c.status === 'active'
  confirmPlan({
    title: suspend ? t('customers.suspend_title', { name: c.name }) : t('customers.resume_title', { name: c.name }),
    request: (confirm) => suspend
      ? api.POST('/customers/{customerId}/suspend', { params: { path: { customerId: c.id } }, body: { confirm } })
      : api.POST('/customers/{customerId}/resume', { params: { path: { customerId: c.id } }, body: { confirm } }),
    onDone: () => { push(suspend ? t('customers.suspended') : t('customers.resumed')); void table.reload() },
  })
}
function created(c: Customer) {
  push(t('customers.created'))
  void router.push(`/customers/${c.id}`)
}
</script>

<template>
  <PageHeader :title="t('customers.title')" :subtitle="t('customers.subtitle')">
    <Button variant="primary" :icon="Plus" @click="creating = true">{{ t('customers.new') }}</Button>
  </PageHeader>
  <BulkBar v-if="bulkOn" resource="customers" delete-kind="customer" :selection="selection" :total="table.total.value" :filter="bulkFilter" @done="table.reload()" />
  <ListView :selection="bulkOn ? selection : undefined" :row-to="(r) => `/customers/${r.id}`" :table="table" :columns="columns" :row-key="(c) => c.id" :caption="t('customers.title')" :empty-title="t('customers.empty')" :empty-text="t('customers.empty_hint')" :empty-icon="Users" :filtered="!!filters.status">
    <template #filters>
      <SelectField v-model="filters.status" class="flt" :label="t('common.status')" :empty="t('common.all')" :options="[{ value: 'active', label: t('status.customer.active') }, { value: 'suspended', label: t('status.customer.suspended') }]" />
      <Switch v-model="showTax" :label="t('customers.show_tax_columns')" />
    </template>
    <template #empty-action><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('customers.new') }}</Button></template>
    <template #cell-name="{ row }"><RouterLink :to="`/customers/${row.id}`" class="entity-link">{{ row.name }}</RouterLink></template>
    <template #cell-status="{ row }"><StatusBadge kind="customer" :value="row.status" /></template>
    <template #cell-summary="{ row }">{{ t('customers.summary', { subscriptions: row.summary.subscriptions, services: row.summary.services }) }}</template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt, 'short') }}</template>
    <template #cell-actions="{ row }">
      <ImpersonateButton :customer-id="row.id" size="s" variant="ghost" />
      <Button size="s" variant="ghost" :icon="row.status === 'active' ? PauseCircle : PlayCircle" @click="toggle(row)">{{ row.status === 'active' ? t('customers.suspend') : t('customers.resume') }}</Button>
    </template>
  </ListView>
  <CustomerFormDialog v-if="creating" @close="creating = false" @saved="created" />
</template>

<style scoped>
.flt { min-width: 10rem; }
</style>
