<script setup lang="ts">
import { computed, type Component } from 'vue'

const props = defineProps<{ icon: Component; label: string; pressed?: boolean; badge?: number; disabled?: boolean }>()
const name = computed(() => (props.badge ? `${props.label} ${props.badge > 99 ? '99+' : props.badge}` : props.label)) // the visible count must be part of the accessible name
</script>

<template>
  <button type="button" class="icon-btn" :aria-label="name" :title="label" :aria-pressed="pressed" :disabled="disabled">
    <component :is="icon" :size="18" aria-hidden="true" />
    <span v-if="badge" class="badge" aria-hidden="true">{{ badge > 99 ? '99+' : badge }}</span>
  </button>
</template>

<style scoped>
.icon-btn { position: relative; display: inline-grid; place-items: center; width: var(--touch); height: var(--touch); border-radius: var(--radius); border: 1px solid transparent;
  background: transparent; color: var(--text-2); cursor: pointer; }
.icon-btn:hover:not(:disabled) { background: var(--surface-2); color: var(--text); }
.icon-btn[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); }
.icon-btn:disabled { opacity: 0.5; cursor: not-allowed; }
.badge { position: absolute; top: 4px; right: 3px; min-width: 1.1rem; height: 1.1rem; padding: 0 3px; border-radius: 999px; background: var(--danger); color: #fff; font-size: 0.68rem; font-weight: 700; display: grid; place-items: center; }
</style>
