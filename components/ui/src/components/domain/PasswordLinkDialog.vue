<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Copy, Mail } from 'lucide-vue-next'
import { errorMessage } from '@/composables/useApi'
import { DEFAULT_LIFETIME, LIFETIMES, linkOptions, type PasswordLinkMode, type PasswordLinkResult } from '@/utils/passwordLink'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import PasswordLinkResultDialog from './PasswordLinkResultDialog.vue'

/**
 * "Passwort-Link senden / kopieren" for a user that exists: a single-use link to set a password (reset, or invitation again).
 * Two ways: by e-mail, or to copy (when no mail is set up). A new link ends the older ones.
 */
const props = defineProps<{
  name: string
  /** Does the call; the body is built here (`sendEmail`, `returnLink`, `expiresInHours`) */
  request: (options: ReturnType<typeof linkOptions>) => Promise<PasswordLinkResult>
  /** customers: remind of "Als Kunde ansehen" */
  customerScope?: boolean
}>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()

const hours = ref(String(DEFAULT_LIFETIME))
const busy = ref<PasswordLinkMode | null>(null)
const error = ref('')
const result = ref<PasswordLinkResult | null>(null)
const mailRequested = ref(false)

async function go(mode: PasswordLinkMode) {
  busy.value = mode
  error.value = ''
  try {
    mailRequested.value = mode === 'email'
    result.value = await props.request(linkOptions(mode, hours.value))
    emit('done')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = null
  }
}
const label = (h: number) => (h === 1 ? t('pwlink.hour1') : h < 48 ? t('pwlink.hours', { count: h }) : t('pwlink.days', { count: h / 24 }))
</script>

<template>
  <PasswordLinkResultDialog v-if="result" :result="result" :name="name" :mail-requested="mailRequested" :customer-scope="customerScope" @close="emit('close')" />
  <Dialog v-else :title="t('pwlink.dialog.title', { name })" @close="emit('close')">
    <div class="stack">
      <p>{{ t('pwlink.dialog.intro', { name }) }}</p>
      <SelectField
        v-model="hours" :label="t('pwlink.lifetime.label')" :hint="t('pwlink.lifetime.hint')" :help="t('pwlink.lifetime.help')" :example="t('pwlink.lifetime.example')"
        :options="LIFETIMES.map((h) => ({ value: String(h), label: label(h) }))"
      />
      <p class="muted small">{{ t('pwlink.dialog.older') }}</p>
      <p v-if="customerScope" class="muted small">{{ t('pwlink.dialog.impersonate') }}</p>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </div>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button :icon="Copy" :busy="busy === 'link'" :disabled="busy !== null" @click="go('link')">{{ t('pwlink.copy') }}</Button>
      <Button variant="primary" :icon="Mail" :busy="busy === 'email'" :disabled="busy !== null" @click="go('email')">{{ t('pwlink.send') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.muted { color: var(--text-muted); margin: 0; }
.small { font-size: 0.9em; }
.err { margin: 0; font-weight: 600; }
</style>
