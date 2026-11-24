<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { qrInput } from '@/utils/mail'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import CopyField from '@/components/ui/CopyField.vue'
import QrCode from '@/components/ui/QrCode.vue'
import type { S } from '@/api/types'

/** Data for Thunderbird, Outlook, Apple Mail and phones. Never contains a password. */
const props = defineProps<{ domain: S['MailDomain']; canManage: boolean }>()
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/mail/domains/{mailDomainId}/client-setup', { params: { path: { mailDomainId: props.domain.id } } })))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="6" @retry="reload">
    <div v-if="data" class="stack">
      <p class="muted">{{ t('mail.setup.intro') }}</p>
      <div class="cols-2">
        <Card :title="t('mail.setup.incoming')">
          <div class="stack-s">
            <CopyField :label="t('mail.setup.server')" :value="data.imap.host" />
            <CopyField :label="t('mail.setup.port')" :value="String(data.imap.port)" />
            <p class="small muted">{{ t('mail.setup.imap_security') }}</p>
          </div>
        </Card>
        <Card :title="t('mail.setup.outgoing')">
          <div class="stack-s">
            <CopyField :label="t('mail.setup.server')" :value="data.smtp.host" />
            <CopyField :label="t('mail.setup.port')" :value="String(data.smtp.port)" />
            <p class="small muted">{{ data.smtp.security === 'starttls' ? t('mail.setup.smtp_starttls') : t('mail.setup.smtp_tls') }} {{ t('mail.setup.smtp_alt') }}</p>
          </div>
        </Card>
      </div>
      <Card :title="t('mail.setup.login')">
        <div class="stack-s">
          <p class="muted">{{ t('mail.setup.username_pattern', { example: data.username }) }}</p>
          <CopyField :label="t('mail.setup.username')" :value="data.username" />
          <p class="small muted">{{ t('mail.setup.password_note') }}</p>
        </div>
      </Card>
      <Card :title="t('mail.setup.mobile')">
        <div class="qr">
          <QrCode v-if="qrInput(data.qrPayload)" :value="data.qrPayload" :label="t('mail.setup.qr_label', { domain: domain.domain })" />
          <div class="stack-s grow">
            <p class="muted">{{ qrInput(data.qrPayload) ? t('mail.setup.qr_text') : t('mail.setup.qr_none') }}</p>
            <CopyField v-if="data.autoconfigUrl" :label="t('mail.setup.autoconfig')" :value="data.autoconfigUrl" />
            <p class="small muted">{{ t('mail.setup.autoconfig_text') }}</p>
            <CopyField v-if="data.webmailUrl" :label="t('mail.setup.webmail')" :value="data.webmailUrl" />
          </div>
        </div>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.qr { display: flex; gap: var(--sp-5); flex-wrap: wrap; align-items: flex-start; }
p { margin-block: 0; }
</style>
