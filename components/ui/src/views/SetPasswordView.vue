<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Hexagon, Fingerprint, KeyRound } from 'lucide-vue-next'
import { api } from '@/api/client'
import { errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { createCredential, webauthnSupported } from '@/utils/webauthn'
import { tokenFromHash } from '@/utils/passwordLink'
import type { S } from '@/api/types'
import TextField from '@/components/ui/TextField.vue'
import Button from '@/components/ui/Button.vue'

/**
 * `/set-password#token=…`: the page of the single-use link (invitation or reset). The token is in the fragment (never sent to a server) and is
 * taken out of the address bar at once. Set the password, sign in, optionally set up a passkey. Works without a passkey.
 */
const { t } = useI18n()
const router = useRouter()
const { startSession, fetchMe } = useAuth()

const MIN = 12
const token = ref('')
const info = ref<S['PasswordLinkInfo'] | null>(null)
const state = ref<'loading' | 'invalid' | 'form' | 'passkey'>('loading')
const name = ref('')
const password = ref('')
const again = ref('')
const error = ref('')
const busy = ref(false)
const passkeyName = ref('')
const passkeySupported = webauthnSupported()

const needsName = computed(() => info.value?.purpose === 'invite' && !info.value.hasPassword)
const tooShort = computed(() => password.value.length > 0 && password.value.length < MIN)
const mismatch = computed(() => again.value.length > 0 && again.value !== password.value)
const ready = computed(() => password.value.length >= MIN && password.value === again.value)

onMounted(async () => {
  token.value = tokenFromHash(window.location.hash)
  if (token.value) window.history.replaceState(null, '', window.location.pathname) // the token does not stay in the address bar or history
  if (!token.value) { state.value = 'invalid'; return }
  try {
    info.value = await unwrap(api.POST('/auth/set-password/check', { body: { token: token.value } }))
    name.value = needsName.value ? info.value.name : ''
    state.value = 'form'
  } catch { state.value = 'invalid' }
})

async function submit() {
  if (!ready.value) return
  busy.value = true
  error.value = ''
  try {
    const res = await unwrap(api.POST('/auth/set-password', { body: { token: token.value, password: password.value, ...(needsName.value && name.value.trim() ? { name: name.value.trim() } : {}) } }))
    token.value = ''
    if ('mfaRequired' in res) { await router.push({ path: '/login', query: { notice: 'password_set' } }); return }
    await startSession(res.token)
    if (passkeySupported) { passkeyName.value = t('setpw.passkey_default_name'); state.value = 'passkey' } else await router.push('/')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function addPasskey() {
  busy.value = true
  error.value = ''
  try {
    const options = await unwrap(api.POST('/me/passkeys/options'))
    const credential = await createCredential(options.publicKey)
    await unwrap(api.POST('/me/passkeys', { body: { optionsId: options.optionsId, name: passkeyName.value.trim() || t('setpw.passkey_default_name'), credential } }))
    await fetchMe()
    await router.push('/')
  } catch (e) { error.value = e instanceof DOMException ? t('passkey.failed') : errorMessage(e) } finally { busy.value = false }
}
const skip = () => router.push('/')
</script>

<template>
  <main class="page">
    <section class="card">
      <h1 class="brand"><Hexagon :size="24" aria-hidden="true" /> {{ t('app.name') }}</h1>

      <p v-if="state === 'loading'" class="muted" aria-live="polite">{{ t('common.loading') }}</p>

      <div v-else-if="state === 'invalid'" class="stack" role="alert">
        <h2>{{ t('setpw.invalid.title') }}</h2>
        <p>{{ t('setpw.invalid.text') }}</p>
        <Button variant="primary" to="/login">{{ t('setpw.to_login') }}</Button>
      </div>

      <form v-else-if="state === 'form' && info" class="form" @submit.prevent="submit">
        <h2>{{ t(info.purpose === 'invite' ? 'setpw.title_invite' : 'setpw.title_reset') }}</h2>
        <p class="muted">{{ t('setpw.intro', { email: info.email }) }}</p>
        <TextField v-if="needsName" v-model="name" :label="t('setpw.name')" :hint="t('setpw.name_hint')" :example="t('setpw.name_example')" autocomplete="name" />
        <TextField
          v-model="password" type="password" :label="t('setpw.password')" :hint="t('setpw.password_hint')" :help="t('setpw.password_help')" :example="t('setpw.password_example')"
          :error="tooShort ? t('setpw.too_short', { min: MIN }) : undefined" autocomplete="new-password" required
        />
        <TextField v-model="again" type="password" :label="t('setpw.again')" :hint="t('setpw.again_hint')" :error="mismatch ? t('setpw.mismatch') : undefined" autocomplete="new-password" required />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <Button variant="primary" type="submit" :icon="KeyRound" :busy="busy" :disabled="!ready" class="go">{{ t('setpw.submit') }}</Button>
        <p class="muted small">{{ t('setpw.sessions_note') }}</p>
      </form>

      <form v-else-if="state === 'passkey'" class="form" @submit.prevent="addPasskey">
        <h2>{{ t('setpw.passkey.title') }}</h2>
        <p class="muted">{{ t('setpw.passkey.text') }}</p>
        <TextField v-model="passkeyName" :label="t('setpw.passkey.name')" :hint="t('setpw.passkey.name_hint')" :example="t('setpw.passkey.name_example')" />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <Button variant="primary" type="submit" :icon="Fingerprint" :busy="busy" class="go">{{ t('setpw.passkey.add') }}</Button>
        <Button variant="ghost" @click="skip">{{ t('setpw.passkey.later') }}</Button>
      </form>
    </section>
  </main>
</template>

<style scoped>
.page { min-height: 100dvh; display: grid; place-items: center; padding: var(--sp-4); background: radial-gradient(60rem 30rem at 0% 0%, var(--accent-soft), transparent 70%), var(--bg); }
.card { width: min(28rem, 100%); padding: var(--sp-6); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-2); display: grid; gap: var(--sp-4); }
.brand { display: flex; align-items: center; gap: var(--sp-2); color: var(--accent); font-size: var(--fs-xl); margin: 0; }
h2 { font-size: var(--fs-l); margin: 0; }
.muted { color: var(--text-muted); margin: 0; }
.small { font-size: 0.9em; }
.go { min-height: var(--touch); }
.err { margin: 0; font-weight: 600; }
</style>
