<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Hexagon } from 'lucide-vue-next'
import { LOCALES, setLocale } from '@/i18n'

/** Frame of the public sign-up pages (no panel, no login): brand, language, one centered column. */
const { t, locale } = useI18n()
</script>

<template>
  <main class="su">
    <header class="top">
      <span class="brand"><Hexagon :size="26" aria-hidden="true" /> {{ t('app.name') }}</span>
      <label class="lang">
        <span class="sr-only">{{ t('common.language') }}</span>
        <select class="control" :value="locale" @change="setLocale(($event.target as HTMLSelectElement).value as (typeof LOCALES)[number])">
          <option v-for="l in LOCALES" :key="l" :value="l">{{ t(`lang.${l}`) }}</option>
        </select>
      </label>
    </header>
    <div class="col"><slot /></div>
  </main>
</template>

<style scoped>
.su { min-height: 100dvh; padding: var(--sp-4); padding-bottom: calc(var(--sp-5) + env(safe-area-inset-bottom, 0px)); background: radial-gradient(60rem 30rem at 0% 0%, var(--accent-soft), transparent 70%), var(--bg); }
.top { display: flex; justify-content: space-between; align-items: center; max-width: 46rem; margin: 0 auto var(--sp-5); gap: var(--sp-3); }
.brand { display: flex; gap: var(--sp-2); align-items: center; font-weight: 700; font-size: var(--fs-l); color: var(--accent); }
.lang { width: 8.5rem; }
.col { max-width: 46rem; margin: 0 auto; display: grid; gap: var(--sp-4); }
</style>
