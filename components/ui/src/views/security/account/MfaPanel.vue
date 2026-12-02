<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, ShieldAlert, Smartphone, KeyRound, RefreshCw, ScanLine } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import QrCode from '@/components/ui/QrCode.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import CopyField from '@/components/ui/CopyField.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'
import SecretDialog from '@/components/ui/SecretDialog.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Two-step sign-in: on/off, set-up with authenticator app (QR code of the otpauth link + the key to type in), recovery codes. */
const { t } = useI18n()
const { fetchMe } = useAuth()
const { push } = useToasts()
const { data: mfa, loading, error, reload } = useLoad(() => unwrap(api.GET('/me/mfa')))

const enroll = ref<S['TotpEnrollment'] | null>(null)
const code = ref('')
const busy = ref(false)
const formError = ref('')
const codes = ref<string[] | null>(null)
const disabling = ref(false)
const steps = computed(() => [
  { id: 'app', label: t('mfa.setup.step_app'), icon: Smartphone },
  { id: 'key', label: t('mfa.setup.step_key'), icon: ScanLine },
  { id: 'code', label: t('mfa.setup.step_code'), icon: KeyRound },
])
const step = ref('app')

async function startEnroll() {
  formError.value = ''
  code.value = ''
  try { enroll.value = await unwrap(api.POST('/me/mfa/totp')); step.value = 'key' } catch (e) { push(errorMessage(e), 'danger') }
}
async function verify() {
  if (!enroll.value) return
  busy.value = true
  formError.value = ''
  try {
    const res = await unwrap(api.POST('/me/mfa/totp/verify', { body: { enrollmentId: enroll.value.enrollmentId, code: code.value.trim() } }))
    enroll.value = null
    push(t('mfa.enabled_toast'))
    if (res.recoveryCodes) codes.value = res.recoveryCodes.codes
    void reload()
    void fetchMe()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
async function disable() {
  await unwrap(api.DELETE('/me/mfa/totp'))
  push(t('mfa.disabled_toast'))
  void reload()
  void fetchMe()
}
async function regenerate() {
  try { codes.value = (await unwrap(api.POST('/me/mfa/recovery-codes'))).codes; void reload() } catch (e) { push(errorMessage(e), 'danger') }
}
const secrets = computed(() => ({ [t('mfa.recovery.codes')]: (codes.value ?? []).join('   ') }))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!mfa" :lines="3" @retry="reload">
    <Card v-if="mfa" :title="t('mfa.title')">
      <p class="state">
        <Badge v-if="mfa.totp.enabled || mfa.passkeys > 0" tone="ok" :icon="ShieldCheck">{{ t('mfa.on') }}</Badge>
        <Badge v-else tone="warn" :icon="ShieldAlert">{{ t('mfa.off') }}</Badge>
        <span class="muted">{{ mfa.totp.enabled ? t('mfa.totp_since', { when: formatDate(mfa.totp.enrolledAt) }) : t('mfa.totp_none') }}</span>
      </p>
      <p class="muted">{{ t('mfa.intro.simple') }}</p>
      <p v-if="mfa.required" class="note"><ShieldAlert :size="16" aria-hidden="true" /> {{ t(`mfa.required_by_${mfa.requiredBy ?? 'tier'}`) }}</p>
      <div class="acts">
        <Button v-if="!mfa.totp.enabled" variant="primary" :icon="Smartphone" @click="startEnroll">{{ t('mfa.enable') }}</Button>
        <template v-else>
          <Button :icon="RefreshCw" @click="regenerate">{{ t('mfa.recovery.regenerate') }}</Button>
          <Button variant="danger" :disabled="mfa.required && mfa.passkeys === 0" @click="disabling = true">{{ t('mfa.disable') }}</Button>
        </template>
      </div>
      <p v-if="mfa.totp.enabled" class="small muted">{{ t('mfa.recovery.remaining', { count: mfa.recoveryCodesRemaining }) }}</p>
    </Card>
  </LoadState>

  <FormDialog v-if="enroll" :title="t('mfa.setup.title')" :busy="busy" :error="formError" :submit-label="t('mfa.setup.confirm')" :disabled="code.trim().length !== 6" @close="enroll = null" @submit="verify">
    <StepIntro :what="t('mfa.setup.what')" :next="t('mfa.setup.next')" />
    <HowItWorks :steps="steps" :current="step" :label="t('mfa.setup.title')" />
    <p class="muted small">{{ t('mfa.setup.scan') }}</p>
    <div class="mfa-qr" @click="step = 'key'">
      <QrCode :value="enroll.otpauthUri" :label="t('mfa.setup.qr_label')" :size="192" />
    </div>
    <p class="muted small">{{ t('mfa.setup.no_qr') }}</p>
    <CopyField :label="t('mfa.setup.key')" :value="enroll.secret" />
    <p class="small"><a :href="enroll.otpauthUri">{{ t('mfa.setup.open_app') }}</a></p>
    <TextField
      v-model="code" required mono autocomplete="one-time-code" :label="t('mfa.setup.code')" :hint="t('mfa.setup.code_hint')" :help="t('mfa.setup.code_help')" :example="t('mfa.setup.code_example')"
      @focusin="step = 'code'"
    />
  </FormDialog>

  <ConfirmDialog v-if="disabling" :title="t('mfa.disable')" :text="t('mfa.disable_text')" :confirm-label="t('mfa.disable')" danger :action="disable" @close="disabling = false" @done="disabling = false" />
  <SecretDialog v-if="codes" :title="t('mfa.recovery.title')" :secrets="secrets" :text="t('mfa.recovery.once')" @close="codes = null" />
</template>

<style scoped>
.mfa-qr { display: flex; justify-content: center; padding: var(--space-3, 12px) 0; }
.state { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0 0 var(--sp-2); }
.acts { display: flex; gap: var(--sp-2); flex-wrap: wrap; margin-top: var(--sp-3); }
.note { display: flex; gap: var(--sp-2); align-items: center; color: var(--warn); font-weight: 600; }
p { margin-block: 0 var(--sp-2); }
</style>
