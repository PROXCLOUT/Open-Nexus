<script setup lang="ts">
import { useI18n } from 'vue-i18n'

/** Single-choice quick filter (toggle buttons): "all" plus the given options. `modelValue === ''` means all. */
defineProps<{ modelValue: string; options: { value: string; label: string }[]; label: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const { t } = useI18n()
</script>

<template>
  <div class="chips" role="group" :aria-label="label">
    <button type="button" class="chip fc-chip" :aria-pressed="modelValue === ''" @click="emit('update:modelValue', '')">{{ t('common.all') }}</button>
    <button v-for="o in options" :key="o.value" type="button" class="chip fc-chip" :aria-pressed="modelValue === o.value" @click="emit('update:modelValue', o.value)">{{ o.label }}</button>
  </div>
</template>

<style scoped>
.chips { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.chip { display: inline-flex; align-items: center; min-height: 2rem; padding: 0 var(--sp-3); border: 1px solid var(--border); border-radius: 999px; background: transparent; color: var(--text-2); font: inherit; font-size: var(--fs-s); font-weight: 600; cursor: pointer; transition: background var(--ease), border-color var(--ease), color var(--ease); }
.chip:hover { color: var(--text); border-color: var(--border-strong); }
.chip[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
@media (prefers-reduced-motion: reduce) { .chip { transition: none; } }
</style>

<style>
/* Not scoped on purpose (see OverflowMenu.vue) */
[data-simple] .fc-chip { min-height: var(--touch); }
</style>
