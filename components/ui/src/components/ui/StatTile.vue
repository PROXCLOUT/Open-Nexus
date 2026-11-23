<script setup lang="ts">
import type { Component } from 'vue'
import Sparkline from './Sparkline.vue'

/** Stat tile: label (sentence case) · value (proportional figures) · optional note · optional trend. */
defineProps<{ label: string; value: string | number; note?: string; icon?: Component; to?: string; trend?: number[]; trendLabel?: string; tone?: 'ok' | 'warn' | 'danger' }>()
</script>

<template>
  <component :is="to ? 'RouterLink' : 'div'" :to="to" class="tile" :class="[{ link: to }, tone && `t-${tone}`]">
    <div class="top">
      <span class="label">{{ label }}</span>
      <component :is="icon" v-if="icon" :size="16" class="ic" aria-hidden="true" />
    </div>
    <div class="value">{{ value }}</div>
    <div class="bottom">
      <span v-if="note" class="note">{{ note }}</span>
      <Sparkline v-if="trend && trend.length > 1" :points="trend" :label="trendLabel ?? label" />
    </div>
  </component>
</template>

<style scoped>
.tile { display: grid; gap: var(--sp-1); padding: var(--sp-4); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-1); color: var(--text); text-decoration: none; min-width: 0; align-content: start; }
.link { transition: border-color var(--ease), box-shadow var(--ease); }
.link:hover { border-color: var(--border-strong); box-shadow: var(--shadow-2); }
.top { display: flex; justify-content: space-between; gap: var(--sp-2); }
.label { color: var(--text-2); font-size: var(--fs-s); }
.ic { color: var(--text-3); flex: none; }
.value { font-size: 1.75rem; font-weight: 650; line-height: 1.15; letter-spacing: -0.02em; font-variant-numeric: tabular-nums; }
.t-ok .value { color: var(--ok); }
.t-warn .value { color: var(--warn); }
.t-danger .value { color: var(--danger); }
.bottom { display: flex; justify-content: space-between; align-items: end; gap: var(--sp-2); }
.note { color: var(--text-2); font-size: var(--fs-s); }
</style>
