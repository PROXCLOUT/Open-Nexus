<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { KeyRound, Smartphone, Fingerprint, Loader } from 'lucide-vue-next'
import { api } from '@/api/client'
import { storeReauthToken, type ReauthPrompt } from '@/api/gate'
import { errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePasskeyStep } from '@/composables/usePasskeyStep'
import { getAssertion, webauthnSupported } from '@/utils/webauthn'
import Dialog from '@/components/ui/Dialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'

/** Asks the person to confirm again (password, TOTP or passkey) before a sensitive action; answers the gate in `api/gate.ts`. */
const props = defineProps<{ prompt: ReauthPrompt }>()
const { t } = useI18n()
const { me } = useAuth()

type Method = 'password' | 'totp' | 'passkey'
const passkeyOnly = computed(() => props.prompt.passkeyOnly === true)
const hasPasskey = computed(() => (me.value?.security?.passkeys ?? 0) > 0 && webauthnSupported())
const methods = computed<Method[]>(() => {
  if (passkeyOnly.value) return ['passkey'] // the deletion policy: password and code do not count
  const list: Method[] = ['password']
  if (me.value?.security?.mfaEnabled) list.push('totp')
  if ((me.value?.security?.passkeys ?? 0) > 0 && webauthnSupported()) list.push('passkey')
  return list
})
const method = ref<Method>(methods.value.includes('passkey') ? 'passkey' : 'password')
const password = ref('')
const code = ref('')
const busy = ref(false)
const error = ref('')
const passkey = usePasskeyStep()
onBeforeUnmount(passkey.cancel)
const icons = { password: KeyRound, totp: Smartphone, passkey: Fingerprint }

async function submit() {
  busy.value = true
  error.value = ''
  try {
    let body: { method: Method; password?: string; code?: string; optionsId?: string; credential?: Awaited<ReturnType<typeof getAssertion>> }
    if (method.value === 'password') body = { method: 'password', password: password.value }
    else if (method.value === 'totp') body = { method: 'totp', code: code.value.trim() }
    else {
      const options = await unwrap(api.POST('/auth/reauth/passkey-options'))
      const credential = await passkey.run((signal) => getAssertion(options.publicKey, { signal }))
      if (!credential) return // the reason is shown by the passkey step
      body = { method: 'passkey', optionsId: options.optionsId, credential }
    }
    const res = await unwrap(api.POST('/auth/reauth', { body }))
    storeReauthToken(res.reauthToken, res.expiresAt)
    props.prompt.settle(res.reauthToken)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function dismiss() {
  passkey.cancel()
  props.prompt.settle(null)
}
</script>

<template>
  <Dialog :title="t('reauth.title')" size="s" @close="dismiss">
    <form id="reauth-form" class="form" @submit.prevent="submit">
      <StepIntro :what="t('reauth.what')" :next="t('reauth.next')" />
      <p v-if="passkeyOnly" class="muted" data-test="reauth-passkey-only">{{ hasPasskey ? t('reauth.passkey_only') : t('reauth.passkey_missing') }}</p>
      <div v-if="methods.length > 1" class="seg" role="group" :aria-label="t('reauth.method')">
        <button v-for="m in methods" :key="m" type="button" :aria-pressed="method === m" @click="method = m">
          <component :is="icons[m]" :size="14" aria-hidden="true" /> {{ t(`auth.method.${m}`) }}
        </button>
      </div>
      <TextField
        v-if="method === 'password'" v-model="password" type="password" autocomplete="current-password" required :label="t('reauth.password')"
        :hint="t('reauth.password_hint')" :help="t('reauth.password_help')" :example="t('reauth.password_example')"
      />
      <TextField
        v-else-if="method === 'totp'" v-model="code" autocomplete="one-time-code" required mono :label="t('reauth.code')"
        :hint="t('reauth.code_hint')" :help="t('reauth.code_help')" :example="t('reauth.code_example')"
      />
      <p v-else class="muted">{{ t('reauth.passkey_hint') }}</p>
      <p v-if="passkey.pending.value" class="waiting" role="status" data-test="reauth-waiting"><Loader :size="16" class="spin" aria-hidden="true" /> {{ t('approval.waiting') }}</p>
      <p v-if="error || passkey.error.value" class="err" role="alert">{{ error || passkey.error.value }}</p>
    </form>
    <template #footer>
      <Button variant="ghost" @click="dismiss">{{ t('common.cancel') }}</Button>
      <Button variant="primary" type="submit" form="reauth-form" :disabled="passkeyOnly && !hasPasskey" :busy="busy || passkey.pending.value">{{ method === 'passkey' ? (passkey.failed.value ? t('approval.retry') : t('reauth.use_passkey')) : t('reauth.confirm') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.waiting { display: flex; align-items: center; gap: var(--sp-2); margin: 0; font-weight: 600; }
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }
.seg { display: flex; gap: var(--sp-1); flex-wrap: wrap; }
.seg button { display: inline-flex; align-items: center; gap: var(--sp-1); min-height: 2.25rem; padding: 0 var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text-2); font: inherit; cursor: pointer; }
.seg button[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); border-color: transparent; font-weight: 600; }
</style>
