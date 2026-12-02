<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { KeyRound, Trash2, UserX, UserCheck, ShieldCheck, ShieldOff } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import type { components } from '@/api/schema'
import Drawer from '@/components/ui/Drawer.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'

type Operator = components['schemas']['Operator']

/**
 * One member of the operator team: role, status, second factor, last sign-in, and what you can do with them (change the role, deactivate and
 * reactivate, password link, remove). `guard` says why deactivating and removing are not offered (oneself, the last active administrator).
 */
const props = defineProps<{ row: Operator; canManage: boolean; roleOptions: { value: string; label: string }[]; guard: 'self' | 'last_admin' | null }>()
const emit = defineEmits<{ close: []; changed: []; link: [row: Operator]; remove: [row: Operator] }>()
const { t } = useI18n()
const { push } = useToasts()

const detail = useLoad(() => unwrap(api.GET('/system/operators/{userId}', { params: { path: { userId: props.row.id } } })))
const current = ref<Operator>({ ...props.row })
const busy = ref(false)
const error = ref('')
watch(() => detail.data.value, (d) => { if (d) current.value = { ...current.value, status: d.status, role: d.role } })
watch(() => props.row, (r) => { current.value = { ...current.value, ...r } })

const security = computed(() => detail.data.value?.security ?? null)
const disabled = computed(() => current.value.status === 'disabled')
const protectedText = computed(() => (props.guard === 'self' ? t('team.person.self') : props.guard === 'last_admin' ? t('team.person.last_admin') : ''))
const roleLabel = (r: { id: string; name: string; builtin: boolean }) => (r.builtin ? t(`team.role.${r.id}.name`) : r.name)

async function run(call: () => Promise<Operator>, done: string) {
  busy.value = true
  error.value = ''
  try {
    current.value = { ...current.value, ...(await call()) }
    push(done)
    emit('changed')
    void detail.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const setRole = (roleId: string) => roleId === current.value.role.id ? undefined
  : run(() => unwrap(api.PUT('/system/operators/{userId}/role', { params: { path: { userId: props.row.id } }, body: { roleId } })), t('team.assign.done', { name: current.value.name, role: roleOptionLabel(roleId) }))
const roleOptionLabel = (id: string) => props.roleOptions.find((o) => o.value === id)?.label ?? id
const toggle = () => run(
  () => unwrap(api.PATCH('/system/operators/{userId}', { params: { path: { userId: props.row.id } }, body: { status: disabled.value ? 'active' : 'disabled' } })),
  t(disabled.value ? 'team.reactivated' : 'team.deactivated', { name: current.value.name }),
)
</script>

<template>
  <Drawer :title="current.name || current.email" side="right" @close="emit('close')">
    <div class="stack">
      <p class="muted">{{ current.email }}</p>
      <dl class="kv">
        <dt>{{ t('common.status') }}</dt>
        <dd><Badge :tone="current.status === 'active' ? 'ok' : current.status === 'disabled' ? 'neutral' : 'info'" dot>{{ t(`team.status.${current.status}`) }}</Badge></dd>
        <dt>{{ t('team.col.role') }}</dt><dd>{{ roleLabel(current.role) }}</dd>
        <template v-if="security">
          <dt>{{ t('members.person.mfa') }}</dt>
          <dd>
            <span v-if="security.totp || security.passkeys > 0" class="with-icon"><ShieldCheck :size="16" aria-hidden="true" /> {{ [security.totp ? t('members.person.totp') : '', security.passkeys > 0 ? t('members.person.passkeys', { count: security.passkeys }) : ''].filter(Boolean).join(', ') }}</span>
            <span v-else class="with-icon muted"><ShieldOff :size="16" aria-hidden="true" /> {{ t('members.person.no_mfa') }}</span>
          </dd>
          <dt>{{ t('members.person.last_login') }}</dt><dd>{{ security.lastLoginAt ? formatDate(security.lastLoginAt, 'long') : t('members.person.never') }}</dd>
        </template>
      </dl>

      <SelectField
        v-if="canManage" :label="t('team.assign.label', { name: current.name })" :model-value="current.role.id" :options="roleOptions" :disabled="busy"
        :hint="t('team.assign.hint')" :help="t('team.assign.help')" :example="t('team.assign.example')" @update:model-value="setRole"
      />
      <p v-if="error" class="err" role="alert">{{ error }}</p>

      <div v-if="canManage" class="acts">
        <Button :icon="KeyRound" @click="emit('link', current)">{{ t('pwlink.action') }}</Button>
        <Button v-if="current.status !== 'invited'" :icon="disabled ? UserCheck : UserX" :busy="busy" :disabled="!disabled && guard !== null" @click="toggle">{{ disabled ? t('members.reactivate') : t('members.deactivate') }}</Button>
        <Button variant="danger" :icon="Trash2" :disabled="guard !== null" @click="emit('remove', current)">{{ t('common.remove') }}</Button>
      </div>
      <p v-if="canManage && protectedText" class="muted small" role="note">{{ protectedText }}</p>
      <p v-if="canManage" class="muted small">{{ t('team.person.deactivate_help') }}</p>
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
