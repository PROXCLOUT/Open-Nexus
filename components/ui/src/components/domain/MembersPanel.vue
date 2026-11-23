<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { UserPlus, Trash2, Users } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from './ListView.vue'
import Button from '@/components/ui/Button.vue'
import ImpersonateButton from './ImpersonateButton.vue'
import Badge from '@/components/ui/Badge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'

/** Users of a customer, or team members of a subscription: list, invite, change role, remove. */
const props = defineProps<{ scope: 'customer' | 'subscription'; id: string; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()

interface Row { userId: string; email: string; name: string | null; role: string; status: 'active' | 'invited'; createdAt: string }
const roles = computed(() => (props.scope === 'customer' ? ['owner', 'admin'] : ['developer', 'editor', 'readonly']))
const table = useTable<Row>((p) => props.scope === 'customer'
  ? unwrap(api.GET('/customers/{customerId}/users', { params: { path: { customerId: props.id }, query: query(p) } }))
  : unwrap(api.GET('/subscriptions/{subscriptionId}/members', { params: { path: { subscriptionId: props.id }, query: query(p) } })), { sort: 'email' })

const columns = computed(() => [
  { key: 'email', label: t('members.user'), sortable: true },
  { key: 'role', label: t('members.role'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'createdAt', label: t('common.created'), hideSmall: true },
  ...(props.canManage ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

const inviting = ref(false)
const removing = ref<Row | null>(null)
const form = reactive({ email: '', name: '', role: '' })
const busy = ref(false)
const error = ref('')

function openInvite() { Object.assign(form, { email: '', name: '', role: roles.value[roles.value.length - 1] }); error.value = ''; inviting.value = true }

async function invite() {
  busy.value = true
  error.value = ''
  try {
    const body = { email: form.email, name: form.name || undefined, role: form.role }
    if (props.scope === 'customer') await unwrap(api.POST('/customers/{customerId}/users', { params: { path: { customerId: props.id } }, body: body as never }))
    else await unwrap(api.POST('/subscriptions/{subscriptionId}/members', { params: { path: { subscriptionId: props.id } }, body: body as never }))
    inviting.value = false
    push(t('members.invited'))
    void table.reload()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function changeRole(row: Row, role: string) {
  try {
    if (props.scope === 'customer') await unwrap(api.PATCH('/customers/{customerId}/users/{userId}', { params: { path: { customerId: props.id, userId: row.userId } }, body: { role } as never }))
    else await unwrap(api.PATCH('/subscriptions/{subscriptionId}/members/{userId}', { params: { path: { subscriptionId: props.id, userId: row.userId } }, body: { role } as never }))
    push(t('members.role_changed'))
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}

const remove = (row: Row) => async () => {
  if (props.scope === 'customer') await unwrap(api.DELETE('/customers/{customerId}/users/{userId}', { params: { path: { customerId: props.id, userId: row.userId } } }))
  else await unwrap(api.DELETE('/subscriptions/{subscriptionId}/members/{userId}', { params: { path: { subscriptionId: props.id, userId: row.userId } } }))
  push(t('members.removed'))
  void table.reload()
}
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(r) => r.userId" :caption="t('members.title')" :empty-title="t('members.empty')" :empty-text="t('members.empty_hint')" :empty-icon="Users">
    <template v-if="canManage" #actions><Button variant="primary" :icon="UserPlus" @click="openInvite">{{ t('members.invite') }}</Button></template>
    <template v-if="canManage" #empty-action><Button variant="primary" :icon="UserPlus" @click="openInvite">{{ t('members.invite') }}</Button></template>
    <template #cell-email="{ row }"><div class="stack-s"><strong>{{ row.name || row.email }}</strong><span v-if="row.name" class="small muted">{{ row.email }}</span></div></template>
    <template #cell-role="{ row }">
      <select v-if="canManage" class="control role" :aria-label="t('members.role')" :value="row.role" @change="changeRole(row, ($event.target as HTMLSelectElement).value)">
        <option v-for="r in roles" :key="r" :value="r">{{ t(`role.${r}`) }}</option>
      </select>
      <template v-else>{{ t(`role.${row.role}`) }}</template>
    </template>
    <template #cell-status="{ row }"><Badge :tone="row.status === 'active' ? 'ok' : 'info'" dot>{{ t(`members.status_${row.status}`) }}</Badge></template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt, 'short') }}</template>
    <template #cell-actions="{ row }">
      <ImpersonateButton v-if="scope === 'customer' && row.status === 'active'" :customer-id="id" :user-id="row.userId" size="s" variant="ghost" />
      <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
    </template>
  </ListView>

  <FormDialog v-if="inviting" :title="t('members.invite')" :busy="busy" :error="error" :submit-label="t('members.send_invite')" @close="inviting = false" @submit="invite">
    <TextField v-model="form.email" type="email" :label="t('members.email')" required />
    <TextField v-model="form.name" :label="t('members.name')" />
    <SelectField v-model="form.role" :label="t('members.role')" :options="roles.map((r) => ({ value: r, label: t(`role.${r}`) }))" :hint="t(`members.role_hint_${scope}`)" />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('members.remove_title')" :text="t('members.remove_text', { name: removing.name || removing.email })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.role { width: auto; min-width: 9rem; }
</style>
