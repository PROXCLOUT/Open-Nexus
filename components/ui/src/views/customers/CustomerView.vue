<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, PauseCircle, PlayCircle, Package, Boxes, Globe, Users } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useDialogs } from '@/composables/useDialogs'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import MembersPanel from '@/components/domain/MembersPanel.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import ImpersonateButton from '@/components/domain/ImpersonateButton.vue'
import TextField from '@/components/ui/TextField.vue'
import SubscriptionTable from '@/views/subscriptions/SubscriptionTable.vue'
import AiAssignmentsPanel from '@/views/ai/AiAssignmentsPanel.vue'
import CustomerAddressCard from '@/components/domain/CustomerAddressCard.vue'
import CustomerFormDialog from './CustomerFormDialog.vue'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data: customer, loading, error, reload } = useLoad(() => unwrap(api.GET('/customers/{customerId}', { params: { path: { customerId: props.id } } })))
useObjectContext(computed(() => customer.value ? {
  name: customer.value.name,
  status: { badge: 'status' as const, kind: 'customer', value: customer.value.status },
  counts: { subscriptions: customer.value.summary.subscriptions, users: customer.value.summary.users },
} : null))

const allowed = computed(() => ['overview', 'subscriptions', 'users', ...(can('ai.assign') ? ['ai'] : []), 'notes'])
const tab = useTabQuery(allowed)
const editing = ref(false)
// State of the last transfer of address and VAT ID to the billing provider; without the connector there is nothing to show
const { data: billing } = useLoad(async () => {
  try { return await unwrap(api.GET('/customers/{customerId}/billing', { params: { path: { customerId: props.id } } })) } catch { return undefined }
})

const notes = ref<string | null>(null)
const savingNotes = ref(false)
async function saveNotes() {
  savingNotes.value = true
  try {
    await unwrap(api.PATCH('/customers/{customerId}', { params: { path: { customerId: props.id } }, body: { notes: notes.value ?? customer.value?.notes ?? '' } }))
    push(t('customers.notes_saved'))
    notes.value = null
    await reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { savingNotes.value = false }
}

function toggle() {
  const c = customer.value
  if (!c) return
  const suspend = c.status === 'active'
  confirmPlan({
    title: suspend ? t('customers.suspend_title', { name: c.name }) : t('customers.resume_title', { name: c.name }),
    request: (confirm) => suspend
      ? api.POST('/customers/{customerId}/suspend', { params: { path: { customerId: c.id } }, body: { confirm } })
      : api.POST('/customers/{customerId}/resume', { params: { path: { customerId: c.id } }, body: { confirm } }),
    onDone: () => { push(suspend ? t('customers.suspended') : t('customers.resumed')); void reload() },
  })
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!customer" :lines="6" @retry="reload">
    <template v-if="customer">
      <PageHeader :title="customer.name" :subtitle="customer.contactEmail">
        <template #status><StatusBadge kind="customer" :value="customer.status" /></template>
        <Button v-if="customer.permissions.includes('customer.update')" variant="primary" :icon="Pencil" @click="editing = true">{{ t('common.edit') }}</Button>
        <template #more>
          <ImpersonateButton :customer-id="customer.id" />
          <Button v-if="can('customer.suspend')" :variant="customer.status === 'active' ? 'danger' : 'primary'" :icon="customer.status === 'active' ? PauseCircle : PlayCircle" @click="toggle">
            {{ customer.status === 'active' ? t('customers.suspend') : t('customers.resume') }}
          </Button>
        </template>
      </PageHeader>

      <div v-if="tab === 'overview'" class="stack">
        <div class="grid">
          <StatTile :label="t('nav.subscriptions')" :value="customer.summary.subscriptions" :icon="Package" />
          <StatTile :label="t('nav.services')" :value="customer.summary.services" :icon="Boxes" />
          <StatTile :label="t('nav.domains')" :value="customer.summary.domains" :icon="Globe" />
          <StatTile :label="t('customers.tab.users')" :value="customer.summary.users" :icon="Users" />
        </div>
        <Card :title="t('customers.details')">
          <dl class="kv">
            <dt>{{ t('customers.kind') }}</dt><dd>{{ t(`customers.kind_${customer.kind}`) }}</dd>
            <dt>{{ t('customers.contact_email') }}</dt><dd>{{ customer.contactEmail }}</dd>
            <dt>{{ t('customers.locale') }}</dt><dd>{{ t(`lang.${customer.locale}`) }}</dd>
            <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(customer.createdAt) }}</dd>
          </dl>
        </Card>
        <CustomerAddressCard :customer="customer" :can-edit="customer.permissions.includes('customer.update')" :sync="billing?.profileSync" @edit="editing = true" />
      </div>
      <SubscriptionTable v-else-if="tab === 'subscriptions'" :customer-id="customer.id" />
      <MembersPanel v-else-if="tab === 'users'" scope="customer" :id="customer.id" :can-manage="can('customer.users.manage')" />
      <AiAssignmentsPanel v-else-if="tab === 'ai'" :customer-id="customer.id" />
      <Card v-else-if="tab === 'notes'" :title="t('customers.tab.notes')">
        <form class="form" @submit.prevent="saveNotes">
          <TextField :model-value="notes ?? customer.notes ?? ''" :label="t('customers.notes')" :hint="t('customers.notes_hint')" multiline :rows="8" @update:model-value="notes = $event" />
          <div><Button type="submit" variant="primary" :busy="savingNotes" :disabled="notes === null">{{ t('common.save') }}</Button></div>
        </form>
      </Card>
      <CustomerFormDialog v-if="editing" :customer="customer" @close="editing = false" @saved="reload" />
    </template>
  </LoadState>
</template>
