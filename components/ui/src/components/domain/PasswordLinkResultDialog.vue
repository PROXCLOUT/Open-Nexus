<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, TriangleAlert, ScanEye } from 'lucide-vue-next'
import { formatDate } from '@/utils/format'
import type { PasswordLinkResult } from '@/utils/passwordLink'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import CopyField from '@/components/ui/CopyField.vue'

/** What happened to a password link: sent, to copy (shown once), or the mail failed and the link is offered instead. */
const props = defineProps<{ result: PasswordLinkResult; name: string; mailRequested?: boolean; customerScope?: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const mailFailed = computed(() => !!props.mailRequested && !props.result.emailSent)
</script>

<template>
  <Dialog :title="t(result.purpose === 'invite' ? 'pwlink.result.title_invite' : 'pwlink.result.title_reset', { name })" @close="emit('close')">
    <div class="stack">
      <p v-if="result.emailSent" class="ok"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('pwlink.result.sent', { name }) }}</p>
      <p v-else-if="mailFailed" class="warn" role="alert"><TriangleAlert :size="18" aria-hidden="true" /> {{ t('pwlink.result.mail_failed') }}</p>
      <template v-if="result.url">
        <CopyField :value="result.url" :label="t('pwlink.result.link')" multiline />
        <p class="muted small">{{ t('pwlink.result.once') }}</p>
      </template>
      <p class="muted small">{{ t('pwlink.result.expires', { when: formatDate(result.expiresAt, 'long') }) }}</p>
      <p class="muted small">{{ t('pwlink.result.older') }}</p>
      <p v-if="customerScope" class="muted small"><ScanEye :size="14" aria-hidden="true" /> {{ t('pwlink.result.impersonate') }}</p>
    </div>
    <template #footer><Button variant="primary" @click="emit('close')">{{ t('common.close') }}</Button></template>
  </Dialog>
</template>

<style scoped>
.ok, .warn { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; font-weight: 600; }
.ok { color: var(--ok-text, var(--ok)); }
.warn { color: var(--warn-text, var(--warn)); }
.small { font-size: 0.9em; }
.muted { color: var(--text-muted); margin: 0; }
</style>
