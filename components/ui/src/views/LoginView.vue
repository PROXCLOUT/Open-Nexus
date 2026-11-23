<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import { errorMessage } from '@/composables/useApi'
import Field from '@/components/Field.vue'
import Button from '@/components/Button.vue'
import LocaleSelect from '@/components/LocaleSelect.vue'

const { t } = useI18n()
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
  <main class="login" data-view="studio">
    <form class="card stack" @submit.prevent="submit">
      <div class="row between">
        <h1>{{ t('app.name') }}</h1>
        <LocaleSelect />
      </div>
      <p class="muted">{{ t('auth.intro') }}</p>
      <Field v-slot="{ id }" :label="t('auth.email')">
        <input :id="id" v-model="email" type="email" autocomplete="username" required />
      </Field>
      <Field v-slot="{ id }" :label="t('auth.password')">
        <input :id="id" v-model="password" type="password" autocomplete="current-password" required />
      </Field>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
      <Button variant="primary" type="submit" :busy="busy">{{ t('auth.login') }}</Button>
    </form>
  </main>
</template>

<style scoped>
.login { min-height: 100vh; display: grid; place-items: center; padding: 1rem; }
form { width: min(26rem, 100%); }
.error { color: var(--danger); font-weight: 600; margin: 0; }
</style>
