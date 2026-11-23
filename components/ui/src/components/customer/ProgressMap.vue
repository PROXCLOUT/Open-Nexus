<script setup lang="ts">
import type { Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Check, Loader2, Circle } from 'lucide-vue-next'

/** A chain of stages that light up as something real advances (domain check, website set-up).
 *  State per stage: done, now (in progress, gently pulsing), wait (not reached yet). Always icon + word, never colour alone. */
export interface Stage { id: string; icon: Component; label: string; hint?: string; state: 'done' | 'now' | 'wait' }
defineProps<{ stages: Stage[]; label: string }>()
const { t } = useI18n()
</script>

<template>
  <ol class="map" :aria-label="label">
    <li v-for="s in stages" :key="s.id" :class="`s-${s.state}`">
      <span class="node" aria-hidden="true"><component :is="s.icon" :size="22" /></span>
      <span class="txt">
        <strong>{{ s.label }}</strong>
        <small v-if="s.hint">{{ s.hint }}</small>
        <span class="state">
          <Check v-if="s.state === 'done'" :size="14" aria-hidden="true" /><Loader2 v-else-if="s.state === 'now'" :size="14" class="spin" aria-hidden="true" /><Circle v-else :size="14" aria-hidden="true" />
          {{ t(`cust.map.${s.state}`) }}
        </span>
      </span>
    </li>
  </ol>
</template>

<style scoped>
.map { text-align: left; list-style: none; margin: 0; padding: 0; display: grid; gap: 0; counter-reset: s; }
.map li { --c: var(--text-3); position: relative; display: grid; grid-template-columns: 3rem minmax(0, 1fr); gap: var(--sp-3); padding-bottom: var(--sp-4); }
.map li:last-child { padding-bottom: 0; }
.map li::before { content: ''; position: absolute; left: 1.5rem; top: 3rem; bottom: 0; width: 3px; margin-left: -1.5px; background: var(--surface-3); }
.map li:last-child::before { display: none; }
.s-done { --c: var(--ok); } .s-now { --c: var(--accent); }
.s-done::before { background: var(--ok); }
.node { display: grid; place-items: center; width: 3rem; height: 3rem; border-radius: 50%; border: 3px solid var(--c); color: var(--c); background: var(--surface); z-index: 1; }
.s-done .node { background: color-mix(in srgb, var(--ok) 14%, var(--surface)); }
.s-now .node { background: var(--accent-soft); animation: pulse 2s ease-in-out infinite; }
.txt { display: grid; gap: 0.1rem; align-content: center; min-width: 0; }
.txt small { color: var(--text-2); }
.state { display: inline-flex; align-items: center; justify-content: center; text-align: center; gap: 0.3rem; font-size: var(--fs-s); font-weight: 600; color: var(--c); }
.s-wait .txt strong { color: var(--text-2); }
.spin { animation: spin 1.2s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@keyframes pulse { 50% { box-shadow: 0 0 0 6px color-mix(in srgb, var(--accent) 18%, transparent); } }
@media (prefers-reduced-motion: reduce) { .s-now .node, .spin { animation: none; } }
@media (max-width: 759px) { .map li { grid-template-columns: 2.5rem minmax(0, 1fr); padding-bottom: var(--sp-3); } .node { width: 2.5rem; height: 2.5rem; } .map li::before { left: 1.25rem; top: 2.5rem; } .txt small { display: none; } .s-now .txt small { display: block; } }
@media (min-width: 760px) {
  .map { grid-auto-flow: column; grid-auto-columns: 1fr; gap: var(--sp-2); }
  .map li { grid-template-columns: 1fr; justify-items: center; align-content: start; text-align: center; padding: 0; gap: var(--sp-2); }
  .txt { align-content: start; }
  .map li::before { left: calc(50% + 1.75rem); right: calc(-50% + 1.75rem); top: 1.5rem; bottom: auto; width: auto; height: 3px; margin: 0; }
  .txt { justify-items: center; }
}
</style>
