<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { UserPlus, Trash2, Users, KeyRound, Copy, UserX, UserCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useSelection } from '@/composables/useSelection'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { DEFAULT_LIFETIME, LIFETIMES, linkOptions, type PasswordLinkMode, type PasswordLinkResult } from '@/utils/passwordLink'
import ListView from './ListView.vue'
import Button from '@/components/ui/Button.vue'
import ImpersonateButton from './ImpersonateButton.vue'
import Badge from '@/components/ui/Badge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import PasswordLinkDialog from './PasswordLinkDialog.vue'
import PasswordLinkResultDialog from './PasswordLinkResultDialog.vue'
import PersonDrawer from './PersonDrawer.vue'
import type { PersonRow } from '@/utils/people'

/** People of a customer, or team members of a subscription: list (click a row for the person), invite, link, change role, deactivate, remove. */
const props = defineProps<{ scope: 'customer' | 'subscription'; id: string; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()

type Row = PersonRow
const roles = computed(() => (props.scope === 'customer' ? ['owner', 'admin'] : ['developer', 'editor', 'readonly']))
const table = useTable<Row>((p) => props.scope === 'customer'
  ? unwrap(api.GET('/customers/{customerId}/users', { params: { path: { customerId: props.id }, query: query(p) } }))
  : unwrap(api.GET('/subscriptions/{subscriptionId}/members', { params: { path: { subscriptionId: props.id }, query: query(p) } })), { sort: 'email' })
const selection = useSelection<Row>((r) => r.userId, table.items, table.total)

const columns = computed(() => [
  { key: 'email', label: t('members.user'), sortable: true },
  { key: 'role', label: t('members.role'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'createdAt', label: t('common.created'), hideSmall: true },
  ...(props.canManage ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

const inviting = ref(false)
const removing = ref<Row | null>(null)
const linking = ref<Row | null>(null)
const opened = ref<Row | null>(null)
const form = reactive({ email: '', name: '', role: '', hours: String(DEFAULT_LIFETIME) })
const busy = ref<PasswordLinkMode | null>(null)
const error = ref('')
const inviteResult = ref<{ result: PasswordLinkResult; name: string; mailRequested: boolean } | null>(null)

function openInvite() { Object.assign(form, { email: '', name: '', role: roles.value[roles.value.length - 1], hours: String(DEFAULT_LIFETIME) }); error.value = ''; inviting.value = true }

async function invite(mode: PasswordLinkMode) {
  busy.value = mode
  error.value = ''
  try {
    const body = { email: form.email, name: form.name || undefined, role: form.role, ...linkOptions(mode, form.hours) }
    const created = props.scope === 'customer'
      ? await unwrap(api.POST('/customers/{customerId}/users', { params: { path: { customerId: props.id } }, body: body as never }))
      : await unwrap(api.POST('/subscriptions/{subscriptionId}/members', { params: { path: { subscriptionId: props.id } }, body: body as never }))
    inviting.value = false
    const link = (created as { passwordLink?: PasswordLinkResult }).passwordLink
    if (link && (link.url || !link.emailSent)) inviteResult.value = { result: link, name: form.name || form.email, mailRequested: mode === 'email' }
    else push(t('members.invited'))
    void table.reload()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = null
  }
}

async function changeRole(row: Row, role: string) {
  try {
    await patch(row, { role })
    push(t('members.role_changed'))
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger'); void table.reload() }
}

async function patch(row: Row, body: { role?: string; status?: string; name?: string }) {
  if (props.scope === 'customer') return unwrap(api.PATCH('/customers/{customerId}/users/{userId}', { params: { path: { customerId: props.id, userId: row.userId } }, body: body as never }))
  return unwrap(api.PATCH('/subscriptions/{subscriptionId}/members/{userId}', { params: { path: { subscriptionId: props.id, userId: row.userId } }, body: { role: body.role } as never }))
}

async function doRemove(row: Row) {
  if (props.scope === 'customer') await unwrap(api.DELETE('/customers/{customerId}/users/{userId}', { params: { path: { customerId: props.id, userId: row.userId } } }))
  else await unwrap(api.DELETE('/subscriptions/{subscriptionId}/members/{userId}', { params: { path: { subscriptionId: props.id, userId: row.userId } } }))
}
const remove = (row: Row) => async () => {
  await doRemove(row)
  push(t('members.removed'))
  void table.reload()
}

const requestLink = (row: Row) => (options: ReturnType<typeof linkOptions>) => props.scope === 'customer'
  ? unwrap(api.POST('/customers/{customerId}/users/{userId}/password-link', { params: { path: { customerId: props.id, userId: row.userId } }, body: options }))
  : unwrap(api.POST('/subscriptions/{subscriptionId}/members/{userId}/password-link', { params: { path: { subscriptionId: props.id, userId: row.userId } }, body: options }))

// Bulk: deactivate / reactivate / remove the ticked people, one after the other (a failure stops with the message, the rest stays ticked)
const bulkBusy = ref(false)
const bulkRemoving = ref(false)
const picked = computed(() => table.items.value.filter((r) => selection.isSelected(r)))
async function bulk(action: 'disabled' | 'active' | 'remove') {
  bulkBusy.value = true
  let done = 0
  try {
    for (const row of picked.value) {
      if (action === 'remove') await doRemove(row)
      else if (row.status !== 'invited') await patch(row, { status: action })
      done++
    }
    push(t('members.bulk_done', { count: done }))
    selection.clear()
  } catch (e) { push(`${t('members.bulk_done', { count: done })} ${errorMessage(e)}`, 'danger') } finally { bulkBusy.value = false; void table.reload() }
}
</script>

<template>
  <div v-if="canManage && selection.count.value > 0" class="bulk" role="region" :aria-label="t('members.bulk')">
    <strong>{{ t('members.bulk_selected', { count: selection.count.value }) }}</strong>
    <template v-if="scope === 'customer'">
      <Button size="s" :icon="UserX" :busy="bulkBusy" @click="bulk('disabled')">{{ t('members.deactivate') }}</Button>
      <Button size="s" :icon="UserCheck" :busy="bulkBusy" @click="bulk('active')">{{ t('members.reactivate') }}</Button>
    </template>
    <Button size="s" variant="danger" :icon="Trash2" :busy="bulkBusy" @click="bulkRemoving = true">{{ t('common.remove') }}</Button>
    <Button size="s" variant="ghost" @click="selection.clear()">{{ t('common.cancel') }}</Button>
  </div>
  <ListView
    :table="table" :columns="columns" :row-key="(r) => r.userId" :caption="t('members.title')" :empty-title="t('members.empty')" :empty-text="t('members.empty_hint')" :empty-icon="Users"
    :selection="canManage ? selection : undefined" :row-click="(r) => (opened = r)"
  >
    <template v-if="canManage" #actions><Button variant="primary" :icon="UserPlus" @click="openInvite">{{ t('members.invite') }}</Button></template>
    <template v-if="canManage" #empty-action><Button variant="primary" :icon="UserPlus" @click="openInvite">{{ t('members.invite') }}</Button></template>
    <template #cell-email="{ row }"><div class="stack-s"><strong>{{ row.name || row.email }}</strong><span v-if="row.name" class="small muted">{{ row.email }}</span></div></template>
    <template #cell-role="{ row }">
      <select v-if="canManage" class="control role" :aria-label="t('members.role')" :value="row.role" @change="changeRole(row, ($event.target as HTMLSelectElement).value)">
        <option v-for="r in roles" :key="r" :value="r">{{ t(`role.${r}`) }}</option>
      </select>
      <template v-else>{{ t(`role.${row.role}`) }}</template>
    </template>
    <template #cell-status="{ row }"><Badge :tone="row.status === 'active' ? 'ok' : row.status === 'disabled' ? 'neutral' : 'info'" dot>{{ t(`members.status_${row.status}`) }}</Badge></template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt, 'short') }}</template>
    <template #cell-actions="{ row }">
      <ImpersonateButton v-if="scope === 'customer' && row.status === 'active'" :customer-id="id" :user-id="row.userId" size="s" variant="ghost" />
      <Button size="s" variant="ghost" :icon="KeyRound" @click="linking = row">{{ t('pwlink.action') }}</Button>
      <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
    </template>
  </ListView>

  <FormDialog v-if="inviting" :title="t('members.invite')" :busy="busy === 'email'" :error="error" :submit-label="t('pwlink.invite_send')" :disabled="busy !== null" @close="inviting = false" @submit="invite('email')">
    <TextField v-model="form.email" type="email" :label="t('members.email')" :hint="t('members.email_hint')" :help="t('members.email_help')" required />
    <TextField v-model="form.name" :label="t('members.name')" :hint="t('members.name_hint')" :example="t('members.name_example')" />
    <SelectField v-model="form.role" :label="t('members.role')" :options="roles.map((r) => ({ value: r, label: t(`role.${r}`) }))" :hint="t(`members.role_hint_${scope}`)" />
    <SelectField
      v-model="form.hours" :label="t('pwlink.lifetime.label')" :hint="t('pwlink.lifetime.hint')" :help="t('pwlink.lifetime.help')" :example="t('pwlink.lifetime.example')"
      :options="LIFETIMES.map((h) => ({ value: String(h), label: h === 1 ? t('pwlink.hour1') : h < 48 ? t('pwlink.hours', { count: h }) : t('pwlink.days', { count: h / 24 }) }))"
    />
    <p class="muted small">{{ t('pwlink.invite_hint') }}</p>
    <p v-if="scope === 'customer'" class="muted small">{{ t('pwlink.dialog.impersonate') }}</p>
    <template #footer-extra>
      <Button :icon="Copy" :busy="busy === 'link'" :disabled="busy !== null || !form.email" @click="invite('link')">{{ t('pwlink.copy') }}</Button>
    </template>
  </FormDialog>
  <PasswordLinkResultDialog v-if="inviteResult" :result="inviteResult.result" :name="inviteResult.name" :mail-requested="inviteResult.mailRequested" :customer-scope="scope === 'customer'" @close="inviteResult = null" />
  <PasswordLinkDialog v-if="linking" :name="linking.name || linking.email" :request="requestLink(linking)" :customer-scope="scope === 'customer'" @close="linking = null" />
  <PersonDrawer
    v-if="opened" :scope="scope" :scope-id="id" :row="opened" :can-manage="canManage" :roles="roles"
    @close="opened = null" @changed="table.reload()" @link="(r) => { opened = null; linking = r }" @remove="(r) => { opened = null; removing = r }"
  />
  <ConfirmDialog v-if="removing" :title="t('members.remove_title')" :text="t('members.remove_text', { name: removing.name || removing.email })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
  <ConfirmDialog v-if="bulkRemoving" :title="t('members.bulk_remove_title', { count: selection.count.value })" :text="t('members.bulk_remove_text')" :confirm-label="t('common.remove')" danger :action="() => bulk('remove')" @close="bulkRemoving = false" />
</template>

<style scoped>
.role { width: auto; min-width: 9rem; }
.bulk { display: flex; flex-wrap: wrap; align-items: center; gap: var(--sp-2); padding: var(--sp-2) var(--sp-3); margin-bottom: var(--sp-2); background: var(--accent-soft); border-radius: var(--radius); }
.muted { color: var(--text-muted); margin: 0; }
.small { font-size: 0.9em; }
</style>
