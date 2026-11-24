<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import { entryProblems, parseEntries } from '@/utils/mail'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import { EXAMPLE } from '@/utils/mail'
import type { S } from '@/api/types'

/** Forwarding (GET/PUT .../forward): destinations one per line, optionally keeping a copy. */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const { t } = useI18n()
const { push } = useToasts()
const path = computed(() => ({ mailDomainId: props.domain.id, mailboxId: props.mailbox.id }))
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward', { params: { path: path.value } })))
const form = reactive({ enabled: false, destinations: '', keepCopy: true })
watch(data, (d) => { if (d) Object.assign(form, { enabled: d.enabled, destinations: (d.destinations ?? []).join('\n'), keepCopy: d.keepCopy }) }, { immediate: true })
const busy = ref(false)
const formError = ref('')
const entries = computed(() => parseEntries(form.destinations))
// destinations are plain addresses
const problems = computed(() => entryProblems(entries.value, (s) => /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]{2,}$/.test(s)))
const invalid = computed(() => (form.enabled && (entries.value.length === 0 || problems.value.invalid.length > 0)))

async function save() {
  busy.value = true
  formError.value = ''
  try {
    await unwrap(api.PUT('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward', {
      params: { path: path.value },
      body: { enabled: form.enabled, destinations: entries.value, keepCopy: form.keepCopy },
    }))
    push(t('mail.forward.saved'))
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <form class="stack" @submit.prevent="save">
      <p class="muted">{{ t('mail.forward.intro') }}</p>
      <p v-if="!domain.allowExternalForwarding" class="small muted">{{ t('mail.forward.internal_only') }}</p>
      <Switch v-model="form.enabled" :disabled="!canManage" :label="t('mail.forward.enabled')" :hint="t('mail.forward.enabled_hint')" />
      <TextField v-model="form.destinations" multiline :rows="4" :disabled="!canManage" :label="t('mail.forward.destinations')" :hint="t('mail.forward.destinations_hint')" :help="t('mail.forward.destinations_help')" :example="EXAMPLE.address" :placeholder="EXAMPLE.address" :error="problems.invalid.length ? t('mail.forward.invalid', { entry: problems.invalid[0] }) : undefined" />
      <Switch v-model="form.keepCopy" :disabled="!canManage" :label="t('mail.forward.keep_copy')" :hint="t('mail.forward.keep_copy_hint')" />
      <p v-if="formError" class="err" role="alert">{{ formError }}</p>
      <div class="row"><Button v-if="canManage" type="submit" variant="primary" :icon="Save" :busy="busy" :disabled="invalid">{{ t('common.save') }}</Button></div>
    </form>
  </LoadState>
</template>
