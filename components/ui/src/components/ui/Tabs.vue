<script setup lang="ts">
import { useId } from 'vue'
import type { Component } from 'vue'

export interface TabItem { id: string; label: string; icon?: Component; badge?: number }
const props = defineProps<{ items: TabItem[]; modelValue: string; label: string }>()
const emit = defineEmits<{ 'update:modelValue': [id: string] }>()
const uid = useId()

function onKey(e: KeyboardEvent) {
  const i = props.items.findIndex((x) => x.id === props.modelValue)
  const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0
  if (e.key === 'Home' || e.key === 'End' || step) {
    e.preventDefault()
    const n = e.key === 'Home' ? 0 : e.key === 'End' ? props.items.length - 1 : (i + step + props.items.length) % props.items.length
    emit('update:modelValue', props.items[n].id)
    document.getElementById(`${uid}-${props.items[n].id}`)?.focus()
  }
}
</script>

<template>
  <div class="tabs" role="tablist" :aria-label="label" @keydown="onKey">
    <button
      v-for="item in items" :id="`${uid}-${item.id}`" :key="item.id" type="button" role="tab" class="tab"
      :aria-selected="item.id === modelValue" :tabindex="item.id === modelValue ? 0 : -1" @click="emit('update:modelValue', item.id)"
    >
      <component :is="item.icon" v-if="item.icon" :size="15" aria-hidden="true" />
      {{ item.label }}
      <span v-if="item.badge" class="count">{{ item.badge }}</span>
    </button>
  </div>
</template>

<style scoped>
.tabs { display: flex; gap: var(--sp-1); border-bottom: 1px solid var(--border); overflow-x: auto; scrollbar-width: thin; margin-bottom: var(--sp-4); }
.tab { display: inline-flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); padding: 0 var(--sp-3); border: 0; border-bottom: 2px solid transparent; background: transparent; color: var(--text-2);
  font-weight: 600; cursor: pointer; white-space: nowrap; margin-bottom: -1px; }
.tab { transition: color var(--ease); }
.tab:hover { color: var(--text); }
.tab[aria-selected="true"] { color: var(--accent); border-bottom-color: var(--accent); }
.count { background: var(--surface-3); border-radius: 999px; font-size: var(--fs-xs); font-weight: 650; padding: 0 0.5rem; line-height: 1.35rem; color: var(--text-2); font-variant-numeric: tabular-nums; }
.tab[aria-selected="true"] .count { background: var(--accent-soft); color: var(--accent); }
</style>
