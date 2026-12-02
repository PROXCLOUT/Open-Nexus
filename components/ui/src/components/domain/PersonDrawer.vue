<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { KeyRound, Trash2, UserX, UserCheck, ShieldCheck, ShieldOff } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { canToggle, type PersonRow } from '@/utils/people'
import Drawer from '@/components/ui/Drawer.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import ImpersonateButton from './ImpersonateButton.vue'

/** One person of a customer (or team member of a subscription): role, status, second factor, last sign-in, and everything you can do with them. */
const props = defineProps<{ scope: 'customer' | 'subscription'; scopeId: string; row: PersonRow; canManage: boolean; roles: string[] }>()
const emit = defineEmits<{ close: []; changed: []; link: [row: PersonRow]; remove: [row: PersonRow] }>()
const { t } = useI18n()
const { push } = useToasts()

const detail = useLoad(async () => props.scope === 'customer'
  ? unwrap(api.GET('/customers/{customerId}/users/{userId}', { params: { path: { customerId: props.scopeId, userId: props.row.userId } } }))
  : unwrap(api.GET('/subscriptions/{subscriptionId}/members/{userId}', { params: { path: { subscriptionId: props.scopeId, userId: props.row.userId } } })))
const current = ref<PersonRow>({ ...props.row })
const name = ref(props.row.name ?? '')
const role = ref(props.row.role)
const busy = ref(false)
const error = ref('')
watch(() => detail.data.value, (d) => { if (d) { current.value = { ...current.value, status: d.status, role: d.role }; role.value = d.role } })

const security = computed(() => detail.data.value?.security ?? null)
const dirty = computed(() => name.value.trim() !== (current.value.name ?? '') || role.value !== current.value.role)

async function save(body: { role?: string; status?: string; name?: string }, done: string) {
  busy.value = true
  error.value = ''
  try {
    const updated = props.scope === 'customer'
      ? await unwrap(api.PATCH('/customers/{customerId}/users/{userId}', { params: { path: { customerId: props.scopeId, userId: props.row.userId } }, body: body as never }))
      : await unwrap(api.PATCH('/subscriptions/{subscriptionId}/members/{userId}', { params: { path: { subscriptionId: props.scopeId, userId: props.row.userId } }, body: { role: body.role, status: body.status } as never }))
    current.value = { ...current.value, ...(updated as Partial<PersonRow>) }
    push(done)
    emit('changed')
    void detail.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const saveProfile = () => save({
  ...(role.value !== current.value.role ? { role: role.value } : {}),
  ...(props.scope === 'customer' && name.value.trim() && name.value.trim() !== (current.value.name ?? '') ? { name: name.value.trim() } : {}),
}, t('members.saved'))
const toggle = () => save({ status: current.value.status === 'disabled' ? 'active' : 'disabled' }, current.value.status === 'disabled' ? t('members.reactivated') : t('members.deactivated'))
</script>

<template>
  <Drawer :title="current.name || current.email" side="right" @close="emit('close')">
    <div class="stack">
      <p class="muted">{{ current.email }}</p>
      <dl class="kv">
        <dt>{{ t('common.status') }}</dt>
        <dd><Badge :tone="current.status === 'active' ? 'ok' : current.status === 'disabled' ? 'neutral' : 'info'" dot>{{ t(`members.status_${current.status}`) }}</Badge></dd>
        <dt>{{ t('members.role') }}</dt><dd>{{ t(`role.${current.role}`) }}</dd>
        <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(current.createdAt, 'short') }}</dd>
        <template v-if="security">
          <dt>{{ t('members.person.mfa') }}</dt>
          <dd>
            <span v-if="security.totp || security.passkeys > 0" class="with-icon"><ShieldCheck :size="16" aria-hidden="true" /> {{ [security.totp ? t('members.person.totp') : '', security.passkeys > 0 ? t('members.person.passkeys', { count: security.passkeys }) : ''].filter(Boolean).join(', ') }}</span>
            <span v-else class="with-icon muted"><ShieldOff :size="16" aria-hidden="true" /> {{ t('members.person.no_mfa') }}</span>
          </dd>
          <dt>{{ t('members.person.last_login') }}</dt><dd>{{ security.lastLoginAt ? formatDate(security.lastLoginAt, 'long') : t('members.person.never') }}</dd>
        </template>
      </dl>

      <form v-if="canManage" class="form" @submit.prevent="saveProfile">
        <TextField v-if="scope === 'customer'" v-model="name" :label="t('members.name')" :hint="t('members.person.name_hint')" :help="t('members.person.name_help')" :example="t('members.name_example')" />
        <SelectField v-model="role" :label="t('members.role')" :options="roles.map((r) => ({ value: r, label: t(`role.${r}`) }))" :hint="t(`members.role_hint_${scope}`)" />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <div><Button type="submit" variant="primary" :busy="busy" :disabled="!dirty">{{ t('common.save') }}</Button></div>
      </form>

      <div v-if="canManage" class="acts">
        <Button :icon="KeyRound" @click="emit('link', current)">{{ t('pwlink.action') }}</Button>
        <Button v-if="canToggle(current)" :icon="current.status === 'disabled' ? UserCheck : UserX" :busy="busy" @click="toggle">{{ current.status === 'disabled' ? t('members.reactivate') : t('members.deactivate') }}</Button>
        <ImpersonateButton v-if="scope === 'customer' && current.status === 'active'" :customer-id="scopeId" :user-id="row.userId" />
        <Button variant="danger" :icon="Trash2" @click="emit('remove', current)">{{ t('common.remove') }}</Button>
      </div>
      <p v-if="canManage" class="muted small">{{ t(`members.person.deactivate_help_${scope}`) }}</p>
    </div>
  </Drawer>
</template>

<style scoped>
.muted { color: var(--text-muted); margin: 0; }
.small { font-size: 0.9em; }
.with-icon { display: inline-flex; align-items: center; gap: var(--sp-1); }
.acts { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.err { margin: 0; font-weight: 600; }
</style>
