<script setup lang="ts">
import type { Component } from 'vue'

export type Tone = 'neutral' | 'ok' | 'warn' | 'danger' | 'info'
defineProps<{ tone?: Tone; icon?: Component; dot?: boolean }>()
</script>

<template>
  <span class="badge" :class="`t-${tone ?? 'neutral'}`">
    <span v-if="dot" class="dot" aria-hidden="true" />
    <component :is="icon" v-else-if="icon" :size="12" aria-hidden="true" />
    <slot />
  </span>
</template>

<style scoped>
.badge { display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.05rem 0.55rem; border-radius: 999px; font-size: var(--fs-s); font-weight: 600; line-height: 1.5; white-space: nowrap;
  color: var(--tone); background: color-mix(in srgb, var(--tone) 11%, var(--surface)); border: 1px solid color-mix(in srgb, var(--tone) 32%, transparent); }
.dot { width: 0.5rem; height: 0.5rem; border-radius: 50%; background: var(--tone); }
.t-neutral { --tone: var(--text-2); }
.t-ok { --tone: var(--ok); }
.t-warn { --tone: var(--warn); }
.t-danger { --tone: var(--danger); }
.t-info { --tone: var(--info); }
</style>
