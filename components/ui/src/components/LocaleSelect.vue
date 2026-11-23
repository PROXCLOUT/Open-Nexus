<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { LOCALES, isLocale } from '@/i18n'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { errorMessage } from '@/composables/useApi'

const { t, locale } = useI18n()
const { changeLocale } = useAuth()
const { push } = useToasts()

async function onChange(e: Event) {
  const value = (e.target as HTMLSelectElement).value
  if (!isLocale(value)) return
  try { await changeLocale(value) } catch (err) { push(errorMessage(err), 'danger') }
}
</script>

<template>
  <label class="locale">
    <span class="sr-only">{{ t('common.language') }}</span>
    <select :value="locale" @change="onChange">
      <option v-for="l in LOCALES" :key="l" :value="l" :lang="l">{{ t(`lang.${l}`) }}</option>
    </select>
  </label>
</template>
