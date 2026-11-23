<script setup lang="ts">
import { ChevronRight } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

export interface Crumb { label: string; to?: string }
defineProps<{ items: Crumb[] }>()
const { t } = useI18n()
</script>

<template>
  <nav :aria-label="t('common.breadcrumbs')" class="bc">
    <ol>
      <li v-for="(c, i) in items" :key="i">
        <RouterLink v-if="c.to && i < items.length - 1" :to="c.to">{{ c.label }}</RouterLink>
        <span v-else :aria-current="i === items.length - 1 ? 'page' : undefined">{{ c.label }}</span>
        <ChevronRight v-if="i < items.length - 1" :size="14" class="sep" aria-hidden="true" />
      </li>
    </ol>
  </nav>
</template>

<style scoped>
ol { display: flex; flex-wrap: wrap; align-items: center; gap: 0.15rem; list-style: none; margin: 0; padding: 0; font-size: var(--fs-s); color: var(--text-2); }
li { display: inline-flex; align-items: center; gap: 0.15rem; min-width: 0; }
a { color: var(--text-2); text-decoration: none; padding: 0.2rem 0.3rem; border-radius: var(--radius-s); }
a:hover { color: var(--text); background: var(--surface-2); }
[aria-current] { color: var(--text); font-weight: 600; padding: 0.2rem 0.3rem; }
.sep { color: var(--text-3); }
</style>
