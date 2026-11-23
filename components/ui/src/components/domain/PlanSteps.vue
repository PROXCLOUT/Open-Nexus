<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { Plan } from '@/api/types'

/** Plan steps as a numbered list. Steps arrive as i18n keys (`plan.x`) with parameters. */
defineProps<{ plan: Plan }>()
const { t, te } = useI18n()

function text(step: { key: string; params?: Record<string, unknown> }) {
  const key = te(step.key) ? step.key : `plan.${step.key}`
  return te(key) ? t(key, step.params ?? {}) : step.key
}
</script>

<template>
  <ol class="steps" :class="{ destructive: plan.destructive }">
    <li v-for="(step, i) in plan.steps" :key="i">{{ text(step) }}</li>
  </ol>
</template>

<style scoped>
.steps { margin: 0; padding-left: 1.4rem; display: grid; gap: var(--sp-2); }
.steps.destructive { border-left: 3px solid var(--danger); padding-left: 2.2rem; }
</style>
