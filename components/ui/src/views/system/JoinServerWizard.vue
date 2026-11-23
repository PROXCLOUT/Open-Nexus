<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Terminal, ShieldCheck, Clock } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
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
    <form v-if="step === 1" id="jw" class="form" @submit.prevent="create">
      <p class="muted">{{ t('servers.connect_intro') }}</p>
      <TextField v-model="form.name" :label="t('servers.name')" :hint="t('servers.name_hint')" required />
      <fieldset class="fs">
        <legend>{{ t('servers.roles') }}</legend>
        <label v-for="r in roles" :key="r" class="chk"><input type="checkbox" :checked="form.roles.includes(r)" @change="toggle(r)" /><span><strong>{{ t(`servers.role.${r}`) }}</strong> <span class="small muted">{{ t(`servers.role_hint.${r}`) }}</span></span></label>
      </fieldset>
      <SelectField v-model="form.expires" :label="t('servers.token_valid')" :options="[{ value: '15', label: t('servers.minutes', { count: 15 }) }, { value: '60', label: t('servers.minutes', { count: 60 }) }, { value: '1440', label: t('servers.hours', { count: 24 }) }]" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </form>

    <div v-else-if="created" class="stack">
      <p class="okline"><ShieldCheck :size="18" aria-hidden="true" /> {{ t('servers.token_created', { name: created.name }) }}</p>
      <CopyField :label="t('servers.install_command')" :value="created.installCommand" multiline />
      <ol class="how">
        <li><Terminal :size="16" aria-hidden="true" /> {{ t('servers.how_1') }}</li>
        <li>{{ t('servers.how_2') }}</li>
        <li>{{ t('servers.how_3') }}</li>
      </ol>
      <p class="small muted"><Clock :size="14" aria-hidden="true" /> {{ t('servers.token_expires', { date: formatDate(created.expiresAt) }) }}</p>
      <p class="small muted">{{ t('servers.token_once') }}</p>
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
