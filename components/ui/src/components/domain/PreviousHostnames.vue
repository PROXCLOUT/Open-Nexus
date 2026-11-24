<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { History } from 'lucide-vue-next'
import { formatDate } from '@/utils/format'
import type { Domain } from '@/api/types'

/** Former names of a renamed domain; while the redirect runs the end date is shown ("leitet weiter bis …"). */
defineProps<{ items: NonNullable<Domain['previousHostnames']> }>()
const { t } = useI18n()
const active = (until?: string | null) => !!until && new Date(until).getTime() > Date.now()
</script>

<template>
  <ul class="plain prev">
    <li v-for="p in items" :key="p.hostname">
      <History :size="16" aria-hidden="true" />
      <code>{{ p.hostname }}</code>
      <span v-if="active(p.redirectUntil)" class="muted">{{ t('domains.prev.redirecting', { date: formatDate(p.redirectUntil, 'short') }) }}</span>
      <span v-else-if="p.redirectUntil" class="muted">{{ t('domains.prev.ended', { date: formatDate(p.redirectUntil, 'short') }) }}</span>
      <span v-else class="muted">{{ t('domains.prev.none') }}</span>
    </li>
  </ul>
</template>

<style scoped>
.prev { display: grid; gap: var(--sp-2); }
.prev li { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
</style>
