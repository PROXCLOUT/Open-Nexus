<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Hexagon } from 'lucide-vue-next'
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
    <form class="card form" @submit.prevent="submit">
      <div class="row between">
        <h1 class="brand"><Hexagon :size="26" aria-hidden="true" /> {{ t('app.name') }}</h1>
        <label class="lang">
          <span class="sr-only">{{ t('common.language') }}</span>
          <select class="control" :value="locale" @change="setLocale(($event.target as HTMLSelectElement).value as (typeof LOCALES)[number])">
            <option v-for="l in LOCALES" :key="l" :value="l">{{ t(`lang.${l}`) }}</option>
          </select>
        </label>
      </div>
      <p class="muted">{{ t('auth.intro') }}</p>
      <TextField v-model="email" :label="t('auth.email')" type="email" autocomplete="username" required />
      <TextField v-model="password" :label="t('auth.password')" type="password" autocomplete="current-password" required />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <Button variant="primary" type="submit" :busy="busy">{{ t('auth.login') }}</Button>
    </form>
  </main>
</template>

<style scoped>
.login { min-height: 100dvh; display: grid; place-items: center; padding: var(--sp-4); }
.card { width: min(26rem, 100%); padding: var(--sp-6); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-2); }
.brand { display: flex; align-items: center; gap: var(--sp-2); color: var(--accent); }
.lang { width: 8.5rem; }
.err { margin: 0; font-weight: 600; }
</style>
