<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, Clock, Server, KeyRound, Terminal, Lock, CheckCircle2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import type { S } from '@/api/types'

/** Connect a server: 1 name, roles and validity, 2 one-time install command (shown once) with explanation. No SSH involved. */
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const roles: S['NodeRole'][] = ['web', 'mail', 'db', 'backup', 'build', 'ai']
const step = ref(1)
const form = reactive({ name: '', roles: ['web'] as S['NodeRole'][], expires: '60' })
const busy = ref(false)
const error = ref('')
const created = ref<S['JoinTokenCreated']>()
const nodeStatus = ref<S['NodeStatus']>()

// The flow lights up with the real state: token created -> waiting for the join command -> tunnel (joining) -> ready (online).
const flow = computed<HowStep[]>(() => [
  { id: 'new', label: t('servers.flow.new'), hint: t('servers.flow.new_hint'), icon: Server },
  { id: 'token', label: t('servers.flow.token'), hint: t('servers.flow.token_hint'), icon: KeyRound },
  { id: 'join', label: t('servers.flow.join'), hint: t('servers.flow.join_hint'), icon: Terminal },
  { id: 'tunnel', label: t('servers.flow.tunnel'), hint: t('servers.flow.tunnel_hint'), icon: Lock },
  { id: 'ready', label: t('servers.flow.ready'), hint: t('servers.flow.ready_hint'), icon: CheckCircle2 },
])
const current = computed(() => (!created.value ? 'new' : nodeStatus.value === 'online' ? 'done' : nodeStatus.value === 'joining' ? 'tunnel' : 'join'))
usePolling(async () => {
  if (!created.value) return
  const nodes = (await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 50, sort: 'name' }) } }))).items
  nodeStatus.value = nodes.find((n) => n.name === created.value?.name)?.status
}, 3000)

function toggle(r: S['NodeRole']) { const i = form.roles.indexOf(r); i >= 0 ? form.roles.splice(i, 1) : form.roles.push(r) }
async function create() {
  busy.value = true
  error.value = ''
  try {
    created.value = await unwrap(api.POST('/system/nodes/join-tokens', { body: { name: form.name.trim(), roles: form.roles, expiresInMinutes: Number(form.expires) } }))
    step.value = 2
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <Dialog :title="t('servers.connect')" size="l" @close="emit('close')">
    <p class="small muted">{{ t('common.step', { current: step, total: 2 }) }}</p>
    <div class="stack">
    <HowItWorks :steps="flow" :current="current" :label="t('servers.flow')" />
    <p class="sr-only" aria-live="polite">{{ nodeStatus === 'online' ? t('servers.joined') : '' }}</p>
    <StepIntro v-if="step === 1" :what="t('servers.intro1_what')" :next="t('servers.intro1_next')" />
    <StepIntro v-else :what="t('servers.intro2_what')" :next="t('servers.intro2_next')" />
    <form v-if="step === 1" id="jw" class="form" @submit.prevent="create">
      <p class="muted">{{ t('servers.connect_intro') }}</p>
      <TextField v-model="form.name" :label="t('servers.name')" :hint="t('servers.name_hint')" :example="t('servers.name_example')" required />
      <fieldset class="fs">
        <legend>{{ t('servers.roles') }}</legend>
        <p class="small muted">{{ t('servers.roles_hint') }}</p>
        <label v-for="r in roles" :key="r" class="chk"><input type="checkbox" :checked="form.roles.includes(r)" @change="toggle(r)" /><span><strong>{{ t(`servers.role.${r}`) }}</strong> <span class="small muted">{{ t(`servers.role_hint.${r}`) }}</span></span></label>
      </fieldset>
      <SelectField v-model="form.expires" :label="t('servers.token_valid')" :hint="t('servers.token_valid_hint')" :help="t('servers.token_valid_help')" :options="[{ value: '15', label: t('servers.minutes', { count: 15 }) }, { value: '60', label: t('servers.minutes', { count: 60 }) }, { value: '1440', label: t('servers.hours', { count: 24 }) }]" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </form>

    <div v-else-if="created" class="stack">
      <p class="okline"><ShieldCheck :size="18" aria-hidden="true" /> {{ t('servers.token_created', { name: created.name }) }}</p>
      <CopyField :label="t('servers.install_command')" :value="created.installCommand" multiline />
      <ol class="how">
        <li>{{ t('servers.how_1') }}</li>
        <li>{{ t('servers.how_2') }}</li>
        <li>{{ t('servers.how_3') }}</li>
      </ol>
      <p class="small muted"><Clock :size="14" aria-hidden="true" /> {{ t('servers.token_expires', { date: formatDate(created.expiresAt) }) }}</p>
      <p class="small muted">{{ t('servers.token_once') }}</p>
    </div>
    </div>

    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ step === 2 ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="step === 1" variant="primary" type="submit" form="jw" :busy="busy" :disabled="!form.name.trim() || !form.roles.length">{{ t('servers.create_token') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: flex-start; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; margin-top: 0.2rem; }
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
.how { margin: 0; padding-left: 1.3rem; display: grid; gap: var(--sp-2); }
</style>
