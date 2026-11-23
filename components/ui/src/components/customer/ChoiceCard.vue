<script setup lang="ts">
import type { Component } from 'vue'

/** Big friendly radio card. Use inside a role="radiogroup"; the native radio stays in the tab order. */
defineProps<{ icon: Component; title: string; hint: string; value: string; name: string }>()
const model = defineModel<string>()
</script>

<template>
  <label class="choice" :class="{ on: model === value }">
    <input v-model="model" type="radio" :name="name" :value="value" class="sr-only" />
    <span class="ic" aria-hidden="true"><component :is="icon" :size="26" /></span>
    <strong>{{ title }}</strong>
    <span class="hint">{{ hint }}</span>
  </label>
</template>

<style scoped>
.choice { display: grid; grid-template-columns: auto 1fr; column-gap: var(--sp-4); row-gap: 0.15rem; align-items: center; padding: var(--sp-4); min-height: 5rem; border: 2px solid var(--border); border-radius: var(--radius-l); background: var(--surface); cursor: pointer; }
.choice:hover { border-color: var(--border-strong); }
.choice.on { border-color: var(--accent-fill); background: var(--accent-soft); }
.choice:has(input:focus-visible) { outline: 3px solid var(--focus); outline-offset: 2px; }
.ic { grid-row: span 2; display: grid; place-items: center; width: 3.25rem; height: 3.25rem; border-radius: 50%; background: var(--accent-soft); color: var(--accent); }
.on .ic { background: var(--surface); }
strong { font-size: var(--fs-l); }
.hint { color: var(--text-2); }
</style>
