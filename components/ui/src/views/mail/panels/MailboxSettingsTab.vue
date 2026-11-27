<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save, Trash2, Skull } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useAuth } from '@/composables/useAuth'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Name, quota, enabled (PATCH) and deleting the mailbox (plan, then confirm). */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const emit = defineEmits<{ changed: []; close: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const { confirmPlan, openPurgeNow } = useDialogs()
const { can } = useAuth()
const purgeSpec = (): PurgeNowSpec => ({ kind: 'mailbox', id: props.mailbox.id, mailDomainId: props.domain.id, name: props.mailbox.address, onDone: () => { emit('changed'); emit('close') } })
const form = reactive({ displayName: props.mailbox.displayName ?? '', quotaMB: String(props.mailbox.quotaMB), enabled: props.mailbox.enabled })
const busy = ref(false)
const formError = ref('')

async function save() {
  busy.value = true
  formError.value = ''
  try {
    await unwrap(api.PATCH('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', {
      params: { path: { mailDomainId: props.domain.id, mailboxId: props.mailbox.id } },
      body: { displayName: form.displayName.trim() || null, quotaMB: Number(form.quotaMB), enabled: form.enabled },
    }))
    push(t('mail.mailbox.saved'))
    emit('changed')
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
function remove() {
  confirmPlan({
    title: t('mail.mailbox.delete_title', { address: props.mailbox.address }),
    request: (confirm) => api.DELETE('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}', { params: { path: { mailDomainId: props.domain.id, mailboxId: props.mailbox.id } }, body: { confirm } }),
    onDone: () => { push(t('mail.mailbox.deleted')); emit('changed'); emit('close') },
    purgeNow: purgeSpec(),
  })
}
</script>

<template>
  <div class="stack">
    <form class="stack" @submit.prevent="save">
      <TextField v-model="form.displayName" :disabled="!canManage" :label="t('mail.mailbox.display_name')" :hint="t('mail.mailbox.display_name_hint')" :help="t('mail.mailbox.display_name_help')" :example="t('mail.mailbox.display_name_example')" :placeholder="t('mail.mailbox.display_name_example')" />
      <TextField v-model="form.quotaMB" type="number" :min="1" :disabled="!canManage" :label="t('mail.mailbox.quota_field')" :hint="t('mail.mailbox.quota_hint_current', { used: mailbox.usedMB })" :help="t('mail.mailbox.quota_help')" :example="t('mail.create.quota_example')" />
      <Switch v-model="form.enabled" :disabled="!canManage" :label="t('mail.mailbox.enabled')" :hint="t('mail.mailbox.enabled_hint')" />
      <p v-if="formError" class="err" role="alert">{{ formError }}</p>
      <div class="row"><Button v-if="canManage" type="submit" variant="primary" :icon="Save" :busy="busy">{{ t('common.save') }}</Button></div>
    </form>
    <Card v-if="canManage" tone="danger" :title="t('mail.mailbox.danger')">
      <p class="muted">{{ t('mail.mailbox.delete_text') }}</p>
      <div class="row">
        <Button variant="danger" :icon="Trash2" @click="remove">{{ t('mail.mailbox.delete') }}</Button>
        <Button v-if="can('system.purge')" variant="danger" :icon="Skull" @click="openPurgeNow(purgeSpec())">{{ mailbox.status === 'pending_deletion' ? t('purge.now') : t('purge.now_direct') }}</Button>
      </div>
      <p v-if="can('system.purge')" class="muted small">{{ t('purge.now_hint') }}</p>
    </Card>
  </div>
</template>
