<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, ExternalLink } from 'lucide-vue-next'
import { api, query, unwrap, useLoad } from '@/composables/useApi'
import { safeWebmailUrl } from '@/utils/mail'
import { useWebmail } from '../useMail'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Webmail (Roundcube) with calendar: opens with one click for a chosen mailbox, without typing a password. */
const props = defineProps<{ domain: S['MailDomain']; canManage: boolean }>()
const { t } = useI18n()
const { open, busy, devNotice } = useWebmail(() => props.domain.id)
const mailboxId = ref('')
const { data, loading, error, reload } = useLoad(async () => {
  const r = await unwrap(api.GET('/mail/domains/{mailDomainId}/mailboxes', { params: { path: { mailDomainId: props.domain.id }, query: query({ perPage: 100, sort: 'address' }) } }))
  if (!mailboxId.value && r.items.length) mailboxId.value = r.items[0].id
  return r.items
})
const options = computed(() => (data.value ?? []).filter((m) => m.status !== 'pending_deletion').map((m) => ({ value: m.id, label: m.address })))
const link = computed(() => safeWebmailUrl(props.domain.webmailUrl))
</script>

<template>
  <Card :title="t('mail.webmail.title')">
    <div class="stack">
      <p class="muted">{{ t('mail.webmail.intro') }}</p>
      <LoadState :loading="loading" :error="error" :ready="!!data" :lines="2" @retry="reload">
        <p v-if="!options.length" class="muted">{{ t('mail.webmail.no_mailbox') }}</p>
        <div v-else class="row pick">
          <SelectField v-model="mailboxId" class="grow" :label="t('mail.webmail.mailbox')" :hint="t('mail.webmail.mailbox_hint')" :options="options" />
          <Button variant="primary" :icon="Globe" :busy="busy" :disabled="!mailboxId" safe @click="open(mailboxId)">{{ t('mail.webmail.open') }}</Button>
        </div>
      </LoadState>
      <p v-if="devNotice" class="note" role="status">{{ t('mail.webmail.dev_notice') }}</p>
      <p v-if="link" class="small"><a :href="link" target="_blank" rel="noopener noreferrer"><ExternalLink :size="14" aria-hidden="true" /> {{ t('mail.webmail.link', { address: link }) }}</a> <span class="muted">{{ t('mail.webmail.link_note') }}</span></p>
    </div>
  </Card>
</template>

<style scoped>
.pick { align-items: flex-end; }
.note { margin: 0; padding: var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface-2); }
p { margin-block: 0; }
</style>
