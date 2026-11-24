<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CalendarDays } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import LoadState from '@/components/domain/LoadState.vue'
import CopyField from '@/components/ui/CopyField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import type { S } from '@/api/types'

/** Calendar and contacts (CalDAV / CardDAV): addresses for the calendar app; always sign in with an app password. */
const props = defineProps<{ domain: S['MailDomain']; mailbox: S['MailMailbox']; canManage: boolean }>()
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/groupware', { params: { path: { mailDomainId: props.domain.id, mailboxId: props.mailbox.id } } })))
const hasUrls = computed(() => !!data.value?.caldavUrl || !!data.value?.carddavUrl || !!data.value?.wellKnownUrl)
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="4" @retry="reload">
    <EmptyState v-if="data && !data.enabled" :icon="CalendarDays" :title="t('mail.groupware.disabled')" :text="t('mail.groupware.disabled_text')" />
    <div v-else-if="data" class="stack">
      <p class="muted">{{ t('mail.groupware.intro') }}</p>
      <p class="hint" role="note">{{ t('mail.groupware.app_password') }}</p>
      <CopyField :label="t('mail.groupware.username')" :value="data.username" />
      <CopyField v-if="data.caldavUrl" :label="t('mail.groupware.caldav')" :value="data.caldavUrl" />
      <CopyField v-if="data.carddavUrl" :label="t('mail.groupware.carddav')" :value="data.carddavUrl" />
      <CopyField v-if="data.wellKnownUrl" :label="t('mail.groupware.wellknown')" :value="data.wellKnownUrl" />
      <p v-if="!hasUrls" class="muted">{{ t('mail.groupware.no_urls') }}</p>
    </div>
  </LoadState>
</template>

<style scoped>
.hint { margin: 0; padding: var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface-2); }
</style>
