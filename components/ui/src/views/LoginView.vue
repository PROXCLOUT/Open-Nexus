<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Hexagon, Globe, ShieldCheck, LifeBuoy } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { errorMessage } from '@/composables/useApi'
import { LOCALES, setLocale } from '@/i18n'
import TextField from '@/components/ui/TextField.vue'
import Button from '@/components/ui/Button.vue'

const { t, locale } = useI18n()
const { login } = useAuth()
const route = useRoute()
const router = useRouter()

const email = ref('')
const password = ref('')
const error = ref('')
const busy = ref(false)

async function submit() {
  busy.value = true
  error.value = ''
  try {
    await login(email.value, password.value)
    const target = String(route.query.redirect ?? '')
    await router.push(target.startsWith('/') && !target.startsWith('//') ? target : '/')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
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
    <form class="card form" @submit.prevent="submit">
      <h2>{{ t('cust.login.welcome') }}</h2>
      <p class="muted">{{ t('auth.intro') }}</p>
      <TextField v-model="email" :label="t('auth.email')" type="email" autocomplete="username" required />
      <TextField v-model="password" :label="t('auth.password')" type="password" autocomplete="current-password" required />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <Button variant="primary" type="submit" :busy="busy" class="go">{{ t('auth.login') }}</Button>
      <label class="lang">
        <span class="sr-only">{{ t('common.language') }}</span>
        <select class="control" :value="locale" @change="setLocale(($event.target as HTMLSelectElement).value as (typeof LOCALES)[number])">
          <option v-for="l in LOCALES" :key="l" :value="l">{{ t(`lang.${l}`) }}</option>
        </select>
      </label>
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
