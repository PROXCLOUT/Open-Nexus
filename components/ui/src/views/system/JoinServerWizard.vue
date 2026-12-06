<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, Clock, Server, FileKey, Terminal, Radar, Fingerprint, CheckCircle2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import type { S } from '@/api/types'

/**
 * Connect a server (ADR-0029): 1 name and address (role web only), 2 join file shown once, install with `install.sh --join <file>` (no token on the
 * command line), live progress by polling. Admission (fingerprint comparison + second signature) happens in the server view.
 */
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const step = ref(1)
const form = reactive({ name: '', address: '', expires: '15' })
const busy = ref(false)
const error = ref('')
const created = ref<S['JoinTokenCreated']>()
const nodeStatus = ref<S['NodeStatus']>()
const nodeId = computed(() => created.value?.nodeId)

const flow = computed<HowStep[]>(() => [
  { id: 'new', label: t('servers.join.flow.new'), hint: t('servers.join.flow.new_hint'), icon: Server },
  { id: 'file', label: t('servers.join.flow.file'), hint: t('servers.join.flow.file_hint'), icon: FileKey },
  { id: 'install', label: t('servers.join.flow.install'), hint: t('servers.join.flow.install_hint'), icon: Terminal },
  { id: 'contact', label: t('servers.join.flow.contact'), hint: t('servers.join.flow.contact_hint'), icon: Radar },
  { id: 'admit', label: t('servers.join.flow.admit'), hint: t('servers.join.flow.admit_hint'), icon: Fingerprint },
  { id: 'ready', label: t('servers.join.flow.ready'), hint: t('servers.join.flow.ready_hint'), icon: CheckCircle2 },
])
/** joining = main server is calling the new one; pending_approval = proof is in, waiting for the operator; online = done */
const current = computed(() => {
  if (!created.value) return 'new'
  switch (nodeStatus.value) {
    case 'online': return 'done'
    case 'pending_approval': return 'admit'
    case 'joining': return 'contact'
    default: return 'install'
  }
})
usePolling(async () => {
  if (!nodeId.value) return
  nodeStatus.value = (await unwrap(api.GET('/system/nodes/{nodeId}', { params: { path: { nodeId: nodeId.value } } }))).status
}, 3000)

async function create() {
  busy.value = true
  error.value = ''
  try {
    created.value = await unwrap(api.POST('/system/nodes/join-tokens', { body: { name: form.name.trim(), address: form.address.trim(), roles: ['web'], expiresInMinutes: Number(form.expires) } }))
    nodeStatus.value = 'joining'
    step.value = 2
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <Dialog :title="t('servers.connect')" size="l" @close="emit('close')">
    <p class="small muted">{{ t('common.step', { current: step, total: 2 }) }}</p>
    <div class="stack">
      <HowItWorks :steps="flow" :current="current" :label="t('servers.join.flow')" />
      <p class="sr-only" aria-live="polite">{{ nodeStatus === 'online' ? t('servers.join.done') : nodeStatus === 'pending_approval' ? t('servers.join.admit_now') : '' }}</p>
      <StepIntro v-if="step === 1" :what="t('servers.join.step1_what')" :next="t('servers.join.step1_next')" />
      <StepIntro v-else :what="t('servers.join.step2_what')" :next="t('servers.join.step2_next')" />

      <form v-if="step === 1" id="jw" class="form" @submit.prevent="create">
        <p class="muted">{{ t('servers.join.intro') }}</p>
        <TextField v-model="form.name" :label="t('servers.name')" :hint="t('servers.name_hint')" :example="t('servers.name_example')" required />
        <TextField v-model="form.address" :label="t('servers.address')" :hint="t('servers.address_hint')" :example="t('servers.address_example')" mono required />
        <p class="small muted">{{ t('servers.role_web_fixed') }}</p>
        <SelectField v-model="form.expires" :label="t('servers.token_valid')" :hint="t('servers.join.valid_hint')" :help="t('servers.token_valid_help')" :options="[{ value: '5', label: t('servers.minutes', { count: 5 }) }, { value: '15', label: t('servers.minutes', { count: 15 }) }, { value: '60', label: t('servers.minutes', { count: 60 }) }]" />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
      </form>

      <div v-else-if="created" class="stack">
        <p class="okline"><ShieldCheck :size="18" aria-hidden="true" /> {{ t('servers.join.created', { name: created.name }) }}</p>
        <CopyField :label="t('servers.join.file')" :value="created.joinFile" multiline />
        <ol class="how">
          <li>{{ t('servers.join.how_1') }}</li>
          <li>{{ t('servers.join.how_2') }}</li>
          <li>{{ t('servers.join.how_3') }}</li>
          <li>{{ t('servers.join.how_4') }}</li>
        </ol>
        <p class="small muted"><Clock :size="14" aria-hidden="true" /> {{ t('servers.token_expires', { date: formatDate(created.expiresAt) }) }}</p>
        <p class="small muted">{{ t('servers.join.once') }}</p>
        <p v-if="nodeStatus" class="row"><StatusBadge kind="node" :value="nodeStatus" /><span v-if="nodeStatus === 'joining'" class="small muted">{{ t('servers.join.waiting') }}</span></p>
      </div>
    </div>

    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ step === 2 ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="step === 2 && nodeId && nodeStatus && nodeStatus !== 'joining'" variant="primary" :to="`/system/nodes/${nodeId}`">{{ t('servers.join.open_server') }}</Button>
      <Button v-if="step === 1" variant="primary" type="submit" form="jw" :busy="busy" :disabled="!form.name.trim() || !form.address.trim()">{{ t('servers.create_token') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
.how { margin: 0; padding-left: 1.3rem; display: grid; gap: var(--sp-2); }
</style>
