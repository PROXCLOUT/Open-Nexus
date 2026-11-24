<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { jobSecrets, useDialogs } from '@/composables/useDialogs'
import { waitForJob } from '@/utils/wordpress'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/** Sets a new administrator password. It is shown once, afterwards nobody can read it again; running sessions of the user end. */
const props = defineProps<{ environmentId: string; installId: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { showSecrets } = useDialogs()

const login = ref('')
const busy = ref(false)
const error = ref('')
const valid = computed(() => login.value === '' || (/^[A-Za-z0-9 ._@-]{1,60}$/.test(login.value) && !login.value.startsWith('-')))

async function submit() {
  if (!valid.value) { error.value = t('wordpress.password_login_invalid'); return }
  busy.value = true
  error.value = ''
  try {
    const job = await unwrap(api.POST('/environments/{environmentId}/wordpress/{installId}/reset-admin-password', {
      params: { path: { environmentId: props.environmentId, installId: props.installId } }, body: login.value ? { userLogin: login.value } : {},
    }))
    // the one-time secret is in the first read of the finished job: read it once, hand it to the dialog
    const done = await waitForJob(() => unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.id } } })))
    const secrets = jobSecrets(done)
    if (done.status !== 'succeeded' || !secrets) { error.value = t('wordpress.action_failed'); return }
    showSecrets({ title: t('wordpress.password_secret_title'), secrets: { [t('wordpress.install_secret_user')]: secrets.userLogin ?? '', [t('wordpress.install_secret_password')]: secrets.password ?? '' }, text: t('wordpress.password_secret_text') })
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog novalidate :title="t('wordpress.password')" :submit-label="t('wordpress.password_action')" :busy="busy" :error="error" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('wordpress.password_what')" :next="t('wordpress.password_next')" />
    <TextField
      v-model="login" autocomplete="off" :label="t('wordpress.password_login')" :error="login && !valid ? t('wordpress.password_login_invalid') : ''"
      :hint="t('wordpress.password_login_hint')" :help="t('wordpress.password_login_help')" :example="t('wordpress.password_login_example')"
    />
  </FormDialog>
</template>
