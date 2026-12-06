<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Hexagon, Fingerprint, LogOut } from 'lucide-vue-next'
import { api } from '@/api/client'
import { errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { reauthPrompt } from '@/api/gate'
import { createCredential, webauthnSupported } from '@/utils/webauthn'
import TextField from '@/components/ui/TextField.vue'
import Button from '@/components/ui/Button.vue'
import ReauthDialog from '@/components/layout/ReauthDialog.vue'

/**
 * `/enrol-passkey`: an operator without a passkey sees only this page after the first sign-in (HP-10). The server enforces it (every other operation
 * answers 403 `auth.passkey_enrolment_required`); this page explains why and registers the passkey. Then the panel opens as usual.
 */
const { t } = useI18n()
const router = useRouter()
const { fetchMe, logout } = useAuth()
const supported = webauthnSupported()
const name = ref(t('enrol.default_name'))
const busy = ref(false)
const error = ref('')

async function enrol() {
  busy.value = true
  error.value = ''
  try {
    const options = await unwrap(api.POST('/me/passkeys/options'))
    const credential = await createCredential(options.publicKey)
    await unwrap(api.POST('/me/passkeys', { body: { optionsId: options.optionsId, name: name.value.trim() || t('enrol.default_name'), credential } }))
    await fetchMe()
    await router.push('/')
  } catch (e) { error.value = e instanceof DOMException ? t('passkey.failed') : errorMessage(e) } finally { busy.value = false }
}
const leave = async () => { await logout(); await router.push('/login') }
</script>

<template>
  <main class="page">
    <form class="card" @submit.prevent="enrol">
      <h1 class="brand"><Hexagon :size="24" aria-hidden="true" /> {{ t('app.name') }}</h1>
      <h2>{{ t('enrol.title') }}</h2>
      <p>{{ t('enrol.why') }}</p>
      <ol class="steps">
        <li>{{ t('enrol.step_name') }}</li>
        <li>{{ t('enrol.step_browser') }}</li>
        <li>{{ t('enrol.step_done') }}</li>
      </ol>
      <p class="muted small">{{ t('enrol.roles') }}</p>
      <TextField v-model="name" :label="t('setpw.passkey.name')" :hint="t('setpw.passkey.name_hint')" :example="t('setpw.passkey.name_example')" />
      <p v-if="!supported" class="err" role="alert">{{ t('passkey.unsupported') }}</p>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <Button variant="primary" type="submit" :icon="Fingerprint" :busy="busy" :disabled="!supported" class="go" data-test="enrol-submit">{{ t('enrol.submit') }}</Button>
      <Button variant="ghost" :icon="LogOut" @click="leave">{{ t('enrol.logout') }}</Button>
    </form>
    <ReauthDialog v-if="reauthPrompt" :prompt="reauthPrompt" />
  </main>
</template>

<style scoped>
.page { min-height: 100dvh; display: grid; place-items: center; padding: var(--sp-4); background: radial-gradient(60rem 30rem at 0% 0%, var(--accent-soft), transparent 70%), var(--bg); }
.card { width: min(30rem, 100%); padding: var(--sp-6); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-2); display: grid; gap: var(--sp-4); }
.brand { display: flex; align-items: center; gap: var(--sp-2); color: var(--accent); font-size: var(--fs-xl); margin: 0; }
h2 { font-size: var(--fs-l); margin: 0; }
p { margin: 0; }
.steps { margin: 0; padding-left: 1.25rem; display: grid; gap: var(--sp-1); }
.muted { color: var(--text-muted); }
.small { font-size: 0.9em; }
.go { min-height: var(--touch); }
.err { font-weight: 600; }
</style>
