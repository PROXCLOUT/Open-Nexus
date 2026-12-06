<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Hexagon, Globe, ShieldCheck, LifeBuoy, Fingerprint, Mail } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { api } from '@/api/client'
import { errorMessage, unwrap } from '@/composables/useApi'
import { getAssertion, webauthnSupported } from '@/utils/webauthn'
import type { MfaChallenge } from '@/composables/useAuth'
import { LOCALES, setLocale } from '@/i18n'
import TextField from '@/components/ui/TextField.vue'
import Button from '@/components/ui/Button.vue'

const { t, locale } = useI18n()
const { login, verifyMfa, loginWithPasskey } = useAuth()
const route = useRoute()
const router = useRouter()

const email = ref('')
const password = ref('')
const error = ref('')
const busy = ref(false)

const notice = computed(() => (route.query.notice === 'password_set' ? t('auth.notice_password_set') : ''))
const forgot = ref(false)
const forgotSent = ref(false)
const sendForgot = () => run(async () => {
  // the answer is always the same, whether the address belongs to an account or not
  await unwrap(api.POST('/auth/password-reset', { body: { email: email.value.trim() } }))
  forgotSent.value = true
})

const challenge = ref<MfaChallenge | null>(null)
const method = ref<'totp' | 'recovery' | 'passkey'>('totp')
const code = ref('')
const passkeyOk = webauthnSupported()

async function finish() {
  const target = String(route.query.redirect ?? '')
  await router.push(target.startsWith('/') && !target.startsWith('//') ? target : '/')
}

async function run(fn: () => Promise<void>) {
  busy.value = true
  error.value = ''
  try { await fn() } catch (e) { error.value = e instanceof DOMException ? t('auth.passkey_failed') : errorMessage(e) } finally { busy.value = false }
}

const submit = () => run(async () => {
  const c = await login(email.value, password.value)
  if (!c) return finish()
  challenge.value = c
  method.value = c.methods.includes('totp') ? 'totp' : c.methods[0]
})

const submitMfa = () => run(async () => {
  const c = challenge.value
  if (!c) return
  if (method.value === 'passkey' && c.passkeyOptions) {
    const credential = await getAssertion(c.passkeyOptions.publicKey)
    await verifyMfa({ challengeId: c.challengeId, method: 'passkey', optionsId: c.passkeyOptions.optionsId, credential })
  } else {
    await verifyMfa({ challengeId: c.challengeId, method: method.value, code: code.value.trim() })
  }
  await finish()
})

const passkeyLogin = () => run(async () => {
  const options = await unwrap(api.POST('/auth/passkey/options', { body: email.value ? { email: email.value } : {} }))
  const credential = await getAssertion(options.publicKey)
  await loginWithPasskey(options.optionsId, credential)
  await finish()
})
</script>

<template>
  <main class="login">
    <aside class="story" aria-hidden="false">
      <h1 class="brand"><Hexagon :size="28" aria-hidden="true" /> {{ t('app.name') }}</h1>
      <p class="tag">{{ t('cust.login.tagline') }}</p>
      <ul class="plain pts">
        <li><Globe :size="20" aria-hidden="true" /> {{ t('cust.login.point_1') }}</li>
        <li><ShieldCheck :size="20" aria-hidden="true" /> {{ t('cust.login.point_2') }}</li>
        <li><LifeBuoy :size="20" aria-hidden="true" /> {{ t('cust.login.point_3') }}</li>
      </ul>
    </aside>
    <form v-if="forgot && !challenge" class="card form" @submit.prevent="sendForgot">
      <h2>{{ t('auth.forgot.title') }}</h2>
      <template v-if="!forgotSent">
        <p class="muted">{{ t('auth.forgot.intro') }}</p>
        <TextField v-model="email" :label="t('auth.email')" type="email" autocomplete="username" required :hint="t('auth.forgot.hint')" :help="t('auth.forgot.help')" />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <Button variant="primary" type="submit" :icon="Mail" :busy="busy" class="go">{{ t('auth.forgot.send') }}</Button>
      </template>
      <p v-else class="muted" role="status">{{ t('auth.forgot.sent') }}</p>
      <Button variant="ghost" @click="forgot = false; forgotSent = false; error = ''">{{ t('common.back') }}</Button>
    </form>
    <form v-else-if="!challenge" class="card form" @submit.prevent="submit">
      <h2>{{ t('cust.login.welcome') }}</h2>
      <p class="muted">{{ t('auth.intro') }}</p>
      <p v-if="notice" class="muted" role="status">{{ notice }}</p>
      <TextField v-model="email" :label="t('auth.email')" type="email" autocomplete="username webauthn" required />
      <TextField v-model="password" :label="t('auth.password')" type="password" autocomplete="current-password" required />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <Button variant="primary" type="submit" :busy="busy" class="go">{{ t('auth.login') }}</Button>
      <Button v-if="passkeyOk" :icon="Fingerprint" :busy="busy" class="go" @click="passkeyLogin">{{ t('auth.login_passkey') }}</Button>
      <p v-if="passkeyOk" class="muted small" data-test="passkey-roles">{{ t('auth.passkey_roles') }}</p>
      <Button variant="ghost" @click="forgot = true; error = ''">{{ t('auth.forgot.link') }}</Button>
      <label class="lang">
        <span class="sr-only">{{ t('common.language') }}</span>
        <select class="control" :value="locale" @change="setLocale(($event.target as HTMLSelectElement).value as (typeof LOCALES)[number])">
          <option v-for="l in LOCALES" :key="l" :value="l">{{ t(`lang.${l}`) }}</option>
        </select>
      </label>
    </form>
    <form v-else class="card form" @submit.prevent="submitMfa">
      <h2>{{ t('auth.mfa.title') }}</h2>
      <p class="muted">{{ t('auth.mfa.intro') }}</p>
      <div v-if="challenge.methods.length > 1" class="seg" role="group" :aria-label="t('auth.mfa.method')">
        <button v-for="m in challenge.methods" :key="m" type="button" :aria-pressed="method === m" @click="method = m">{{ t(`auth.method.${m}`) }}</button>
      </div>
      <TextField
        v-if="method !== 'passkey'" v-model="code" :label="method === 'totp' ? t('auth.mfa.code') : t('auth.mfa.recovery')" autocomplete="one-time-code" mono required
        :hint="method === 'totp' ? t('auth.mfa.code_hint') : t('auth.mfa.recovery_hint')" :help="method === 'totp' ? t('auth.mfa.code_help') : t('auth.mfa.recovery_help')"
        :example="method === 'totp' ? t('auth.mfa.code_example') : t('auth.mfa.recovery_example')"
      />
      <p v-else class="muted">{{ t('auth.mfa.passkey_hint') }}</p>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <Button variant="primary" type="submit" :busy="busy" class="go">{{ t('auth.mfa.verify') }}</Button>
      <Button variant="ghost" @click="challenge = null; code = ''; error = ''">{{ t('common.back') }}</Button>
    </form>
  </main>
</template>

<style scoped>
.login { min-height: 100dvh; display: grid; grid-template-columns: minmax(0, 1fr); align-content: center; gap: var(--sp-5); padding: var(--sp-4); padding-bottom: calc(var(--sp-4) + env(safe-area-inset-bottom, 0px)); background: radial-gradient(60rem 30rem at 0% 0%, var(--accent-soft), transparent 70%), var(--bg); }
.story { display: grid; gap: var(--sp-3); max-width: 30rem; margin-inline: auto; width: 100%; }
.brand { display: flex; align-items: center; gap: var(--sp-2); color: var(--accent); font-size: var(--fs-xl); }
.tag { margin: 0; font-size: var(--fs-l); color: var(--text-2); }
.pts { display: none; gap: var(--sp-3); margin-top: var(--sp-3); }
.pts li { display: flex; gap: var(--sp-3); align-items: center; }
.pts svg { color: var(--accent); flex: none; }
.card { width: min(26rem, 100%); margin-inline: auto; padding: var(--sp-6); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-2); }
.card h2 { font-size: var(--fs-xl); }
.go { min-height: var(--touch); }
.lang { width: 8.5rem; justify-self: end; }
.seg { display: flex; gap: var(--sp-1); flex-wrap: wrap; }
.seg button { min-height: 2.25rem; padding: 0 var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text-2); font: inherit; cursor: pointer; }
.seg button[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); border-color: transparent; font-weight: 600; }
.err { margin: 0; font-weight: 600; }
@media (min-width: 900px) {
  .login { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: var(--sp-7); padding: var(--sp-7); }
  .story { margin: 0 0 0 auto; }
  .card { margin: 0 auto 0 0; }
  .pts { display: grid; }
  .brand { font-size: 2rem; }
  .tag { font-size: 1.35rem; color: var(--text); }
}
</style>
