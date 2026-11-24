<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import type { S } from '@/api/types'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import { buildSftpPayload, emptySftpForm, validateSftp, type SftpSettings } from './sftpPayload'

/** New SFTP/SSH access: user name, access type, password (generated or own) and/or SSH key, root folder. */
const props = defineProps<{ environmentId: string; settings: SftpSettings; services: S['Service'][]; simple: boolean }>()
const emit = defineEmits<{ close: []; created: [user: S['SshUserCreated']] }>()
const { t } = useI18n()

const form = reactive(emptySftpForm())
const submitted = ref(false)
const busy = ref(false)
const error = ref('')
const errors = computed(() => validateSftp(form, props.settings))
const msg = (k?: string) => (submitted.value && k ? t(k, { min: props.settings.passwordMinLength }) : undefined)
const passwordAllowed = computed(() => props.settings.allowPasswordAuth)
const rootOptions = computed(() => props.services.map((s) => ({ value: s.id, label: s.name })))

async function submit() {
  submitted.value = true
  if (Object.keys(errors.value).length > 0) return
  busy.value = true
  error.value = ''
  try {
    const created = await unwrap(api.POST('/environments/{environmentId}/ssh-users', { params: { path: { environmentId: props.environmentId } }, body: buildSftpPayload(form, props.settings) }))
    emit('created', created)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('sftp.create_title')" size="l" :busy="busy" :error="error" :submit-label="t('sftp.create')" @close="emit('close')" @submit="submit">
    <TextField
      v-model="form.username" :label="t('sftp.username')" required autocomplete="off" mono :error="msg(errors.username)"
      :hint="t('sftp.username_hint')" :help="t('sftp.username_help')" :example="t('sftp.username_example')"
    />

    <fieldset v-if="!simple" class="grp">
      <legend>{{ t('sftp.access') }}</legend>
      <label class="opt"><input v-model="form.access" type="radio" value="sftp" /><span><strong>{{ t('sftp.access_sftp') }}</strong><small>{{ t('sftp.access_sftp_hint') }}</small></span></label>
      <label class="opt"><input v-model="form.access" type="radio" value="ssh" /><span><strong>{{ t('sftp.access_ssh') }}</strong><small>{{ t('sftp.access_ssh_hint') }}</small></span></label>
    </fieldset>

    <fieldset class="grp" :aria-describedby="errors.auth && submitted ? 'sftp-auth-err' : undefined">
      <legend>{{ t('sftp.auth') }}</legend>
      <template v-if="passwordAllowed">
        <Switch v-model="form.usePassword" :label="t('sftp.auth_password')" :hint="t('sftp.auth_password_hint')" :help="t('sftp.auth_password_help')" />
        <div v-if="form.usePassword" class="sub">
          <label class="opt"><input v-model="form.passwordMode" type="radio" value="generate" /><span><strong>{{ t('sftp.pw_generate') }}</strong><small>{{ t('sftp.pw_generate_hint') }}</small></span></label>
          <label class="opt"><input v-model="form.passwordMode" type="radio" value="own" /><span><strong>{{ t('sftp.pw_own') }}</strong></span></label>
          <TextField
            v-if="form.passwordMode === 'own'" v-model="form.password" type="password" :label="t('sftp.password')" autocomplete="new-password"
            :hint="t('sftp.password_hint', { min: settings.passwordMinLength })" :error="msg(errors.password)"
          />
        </div>
      </template>
      <p v-else class="muted">{{ t('sftp.password_disabled') }}</p>
      <Switch v-if="!simple || !passwordAllowed" v-model="form.useKey" :label="t('sftp.auth_key')" :hint="t('sftp.auth_key_hint')" :help="t('sftp.auth_key_help')" />
      <TextField
        v-if="form.useKey" v-model="form.publicKey" multiline :rows="3" mono :label="t('sftp.public_key')" :placeholder="t('sftp.public_key_placeholder')"
        :hint="t('sftp.public_key_hint')" :example="t('sftp.public_key_example')" :error="msg(errors.publicKey)"
      />
      <p v-if="submitted && errors.auth" id="sftp-auth-err" class="err" role="alert">{{ t(errors.auth) }}</p>
    </fieldset>

    <SelectField
      v-if="rootOptions.length > 0 && !simple" v-model="form.serviceId" :label="t('sftp.root')" :options="rootOptions" :empty="t('sftp.root_env')"
      :hint="t('sftp.root_hint')" :help="t('sftp.root_help')"
    />
  </FormDialog>
</template>

<style scoped>
.grp { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-3); margin: 0; }
.grp legend { font-weight: 600; padding: 0 var(--sp-2); }
.sub { display: grid; gap: var(--sp-2); padding-left: var(--sp-5); }
.opt { display: flex; gap: var(--sp-3); align-items: flex-start; cursor: pointer; }
.opt input { margin-top: 0.3rem; }
.opt span { display: grid; }
.opt small { color: var(--text-2); }
</style>
