<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap } from '@/composables/useApi'
import { useJobAction } from '@/composables/useJobAction'
import { showJobSecrets } from '../useMail'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** POST .../password: own password or a generated one-time password (shown once from the finished job). */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { run } = useJobAction()
const form = reactive({ password: '', oneTime: false, revokeSessions: true })
const busy = ref(false)
const valid = computed(() => form.oneTime || form.password.length >= 8)

async function submit() {
  busy.value = true
  await run(
    () => unwrap(api.POST('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/password', {
      params: { path: { mailDomainId: props.domain.id, mailboxId: props.mailbox.id } },
      body: { oneTimePassword: form.oneTime, revokeSessions: form.revokeSessions, ...(form.oneTime ? {} : { password: form.password }) },
    })),
    t('mail.password.changed'),
    (job) => {
      form.password = ''
      if (job.status === 'succeeded') showJobSecrets(job, t('mail.onetime_password.title'))
      emit('changed')
    },
  )
  busy.value = false
}
</script>

<template>
  <form class="stack" @submit.prevent="submit">
    <p class="muted">{{ t('mail.password.intro') }}</p>
    <Switch v-model="form.oneTime" :disabled="!canManage" :label="t('mail.password.one_time')" :hint="t('mail.password.one_time_hint')" :help="t('mail.password.one_time_help')" />
    <TextField v-if="!form.oneTime" v-model="form.password" type="password" required autocomplete="new-password" :disabled="!canManage" :label="t('mail.password.new')" :hint="t('mail.password.hint')" :help="t('mail.password.help')" :example="t('mail.password.example')" />
    <Switch v-model="form.revokeSessions" :disabled="!canManage" :label="t('mail.password.revoke')" :hint="t('mail.password.revoke_hint')" />
    <div class="row"><Button v-if="canManage" type="submit" variant="primary" :busy="busy" :disabled="!valid">{{ t('mail.password.set') }}</Button></div>
  </form>
</template>
