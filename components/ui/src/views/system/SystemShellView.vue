<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, SquareTerminal } from 'lucide-vue-next'
import { api, ApiError, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { requestApproval } from '@/api/gate'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import type { S } from '@/api/types'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Dialog from '@/components/ui/Dialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import SystemShellPanel from './SystemShellPanel.vue'
import OperatorCellOpen from './OperatorCellOpen.vue'
import { SHELL_DURATIONS, formValid, problemKey, reasonProblem, sessionBody, type ShellForm } from './systemshell'

/**
 * Einstellungen › System-Terminal (capability `system.shell`, Administrator): break-glass root shell on the host (ADR-0027). The page says what it
 * is, what happens to the session (recorded, ends at a fixed time) and what the person has to do: reason, duration, fresh confirmation (automatic)
 * and the second signature on the approval page of nexusd. The control plane cannot open it alone.
 */
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const nodes = useLoad(() => unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100 }) } })))
const nodeOptions = computed(() => (nodes.data.value?.items ?? []).map((n) => ({ value: n.id, label: n.name })))
const mayShell = computed(() => can('system.shell'))

const dialog = ref(false)
const busy = ref(false)
const error = ref('')
const hostShellOff = ref(false) // nexusd answered hostshell.disabled: show how to switch it on temporarily (and off again)
const session = ref<S['SystemShellSession'] | null>(null)
const endedReason = ref('')
const form = reactive<ShellForm>({ nodeId: '', reason: '', durationMinutes: 15 })

const durationOptions = SHELL_DURATIONS.map((m) => ({ value: String(m), label: t('sysshell.minutes', { n: m }) }))
const reasonError = computed(() => {
  const p = form.reason === '' ? null : reasonProblem(form.reason)
  return p ? t(`sysshell.reason_${p}`) : ''
})

function openDialog() {
  error.value = ''
  form.nodeId ||= nodeOptions.value[0]?.value ?? ''
  dialog.value = true
}

async function start() {
  if (!formValid(form) || busy.value) return
  busy.value = true
  error.value = ''
  try {
    // 1. the second signature on the approval page of nexusd (bound to this server and this operation); 2. the call (fresh confirmation is asked for by the client)
    const approval = await requestApproval('host.shell.open', { type: 'node', id: form.nodeId })
    if (!approval) return
    session.value = await unwrap(api.POST('/system/nodes/{nodeId}/shell-sessions', {
      params: { path: { nodeId: form.nodeId } },
      body: { ...sessionBody(form, 120, 30), approval },
    }))
    endedReason.value = ''
    dialog.value = false
    form.reason = ''
  } catch (e) {
    const code = e instanceof ApiError ? e.problem.code : undefined
    if (code === 'hostshell.disabled') hostShellOff.value = true
    const key = problemKey(code)
    error.value = key ? t(key) : errorMessage(e)
  } finally { busy.value = false }
}

function ended(reason: string) {
  session.value = null
  endedReason.value = reason
  push(t(reason === 'unavailable' ? 'sysshell.unavailable' : 'sysshell.ended'))
}
</script>

<template>
  <PageHeader :title="t('sysshell.title')" :subtitle="t('sysshell.subtitle')" />
  <LoadState :loading="nodes.loading.value" :error="nodes.error.value" @retry="nodes.reload">
    <SystemShellPanel v-if="session" :session="session" @ended="ended" />
    <template v-else>
      <Card v-if="mayShell" :title="t('sysshell.card_title')" tone="danger">
        <p class="warn"><ShieldAlert :size="18" aria-hidden="true" /> <strong>{{ t('sysshell.warning') }}</strong></p>
        <ul class="rules">
          <li>{{ t('sysshell.rule_recorded') }}</li>
          <li>{{ t('sysshell.rule_signature') }}</li>
          <li>{{ t('sysshell.rule_time') }}</li>
          <li>{{ t('sysshell.rule_incus') }}</li>
          <li>{{ t('sysshell.rule_enable') }}</li>
        </ul>
        <p v-if="hostShellOff" class="warn" role="note" data-test="hostshell-disabled-notice">{{ t('sysshell.disabled_notice') }}</p>
        <p v-if="endedReason" class="muted" role="status">{{ t('sysshell.ended_note') }}</p>
        <div class="actions"><Button variant="danger" :icon="SquareTerminal" :disabled="!nodeOptions.length" @click="openDialog">{{ t('sysshell.open') }}</Button></div>
      </Card>
      <Card v-else :title="t('sysshell.card_title')"><p class="muted">{{ t('sysshell.no_permission') }}</p></Card>
    </template>
    <OperatorCellOpen v-if="can('terminal.use')" class="below" />
  </LoadState>

  <Dialog v-if="dialog" :title="t('sysshell.dialog_title')" @close="dialog = false">
    <p class="warn"><ShieldAlert :size="18" aria-hidden="true" /> {{ t('sysshell.dialog_intro') }}</p>
    <SelectField
      v-model="form.nodeId" required :options="nodeOptions" :label="t('sysshell.node')" :hint="t('sysshell.node_hint')" :help="t('sysshell.node_help')" :example="t('sysshell.node_example')"
    />
    <TextField
      v-model="form.reason" multiline :rows="3" required :label="t('sysshell.reason')" :hint="t('sysshell.reason_hint')" :help="t('sysshell.reason_help')" :example="t('sysshell.reason_example')"
      :placeholder="t('sysshell.reason_example')" :error="reasonError"
    />
    <SelectField
      :model-value="String(form.durationMinutes)" required :options="durationOptions" :label="t('sysshell.duration')" :hint="t('sysshell.duration_hint')" :help="t('sysshell.duration_help')"
      :example="t('sysshell.duration_example')" @update:model-value="form.durationMinutes = Number($event)"
    />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template #footer>
      <Button variant="ghost" @click="dialog = false">{{ t('common.cancel') }}</Button>
      <Button variant="danger" :icon="SquareTerminal" :busy="busy" :disabled="!formValid(form)" @click="start">{{ t('sysshell.sign_and_open') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.warn { display: flex; gap: var(--sp-2); align-items: flex-start; color: var(--danger); margin: 0 0 var(--sp-3); }
.rules { margin: 0 0 var(--sp-3); padding-left: var(--sp-5); display: grid; gap: var(--sp-1); }
.actions { margin-top: var(--sp-3); }
.below { margin-top: var(--sp-5); display: block; }
.err { color: var(--danger); margin: 0; }
</style>
