<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { fromLocalInput, toLocalInput } from '@/utils/mail'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Out-of-office reply (GET/PUT .../autoresponder). */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()
const path = computed(() => ({ mailDomainId: props.domain.id, mailboxId: props.mailbox.id }))
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder', { params: { path: path.value } })))
const form = reactive({ enabled: false, subject: '', body: '', from: '', until: '' })
watch(data, (d) => { if (d) Object.assign(form, { enabled: d.enabled, subject: d.subject ?? '', body: d.body ?? '', from: toLocalInput(d.from), until: toLocalInput(d.until) }) }, { immediate: true })
const busy = ref(false)
const formError = ref('')
const rangeBad = computed(() => !!form.from && !!form.until && new Date(form.until) <= new Date(form.from))

async function save() {
  busy.value = true
  formError.value = ''
  try {
    await unwrap(api.PUT('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder', {
      params: { path: path.value },
      body: { enabled: form.enabled, subject: form.subject, body: form.body, from: fromLocalInput(form.from), until: fromLocalInput(form.until) },
    }))
    push(t('mail.auto.saved'))
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <form class="stack" @submit.prevent="save">
      <p class="muted">{{ t('mail.auto.intro') }}</p>
      <Switch v-model="form.enabled" :disabled="!canManage" :label="t('mail.auto.enabled')" :hint="t('mail.auto.enabled_hint')" />
      <TextField v-model="form.subject" :disabled="!canManage" :label="t('mail.auto.subject')" :hint="t('mail.auto.subject_hint')" :help="t('mail.auto.subject_help')" :example="t('mail.auto.subject_example')" :placeholder="t('mail.auto.subject_example')" />
      <TextField v-model="form.body" multiline :rows="5" :disabled="!canManage" :label="t('mail.auto.body')" :hint="t('mail.auto.body_hint')" :help="t('mail.auto.body_help')" :example="t('mail.auto.body_example')" :placeholder="t('mail.auto.body_example')" />
      <div class="cols-2">
        <TextField v-model="form.from" type="datetime-local" :disabled="!canManage" :label="t('mail.auto.from')" :hint="t('mail.auto.from_hint')" :help="t('mail.auto.from_help')" />
        <TextField v-model="form.until" type="datetime-local" :disabled="!canManage" :label="t('mail.auto.until')" :hint="t('mail.auto.until_hint')" :help="t('mail.auto.until_help')" :error="rangeBad ? t('mail.auto.range_bad') : undefined" />
      </div>
      <p v-if="formError" class="err" role="alert">{{ formError }}</p>
      <div class="row"><Button v-if="canManage" type="submit" variant="primary" :icon="Save" :busy="busy" :disabled="rangeBad">{{ t('common.save') }}</Button></div>
    </form>
  </LoadState>
</template>
