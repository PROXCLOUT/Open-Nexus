<script setup lang="ts">
import { computed, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Check, X } from 'lucide-vue-next'

export interface HowStep { id: string; label: string; icon?: Component; hint?: string; /** overrides the state derived from `current` */ state?: 'done' | 'current' | 'todo' | 'failed'; /** visually distinct (destructive) step */ tone?: 'danger' }
/** Compact step diagram (icons, labels, connectors). The state of each step comes from `current` (id; an unknown id means "all done") or per-step `state`. Horizontal when wide, vertical when narrow. */
const props = defineProps<{ steps: HowStep[]; current?: string; label: string; vertical?: boolean }>()
const { t } = useI18n()

const items = computed(() => {
  const at = props.steps.findIndex((s) => s.id === props.current)
  return props.steps.map((s, i) => ({ ...s, st: s.state ?? (props.current === undefined ? 'todo' : at < 0 ? 'done' : i < at ? 'done' : i === at ? 'current' : 'todo') }))
})
</script>

<template>
  <ol class="how" :class="{ vertical }" :aria-label="label">
    <li v-for="s in items" :key="s.id" :class="[`st-${s.st}`, s.tone && `tone-${s.tone}`]" :aria-current="s.st === 'current' ? 'step' : undefined">
      <span class="node" aria-hidden="true">
        <Check v-if="s.st === 'done'" :size="16" />
        <X v-else-if="s.st === 'failed'" :size="16" />
        <component :is="s.icon" v-else-if="s.icon" :size="16" />
      </span>
      <span class="txt">
        <span class="lb">{{ s.label }}<span class="sr-only"> ({{ t(`step.state.${s.st}`) }})</span></span>
        <span v-if="s.hint" class="ht">{{ s.hint }}</span>
      </span>
    </li>
  </ol>
</template>

<style scoped>
.how { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-3); }
li { position: relative; display: flex; gap: var(--sp-3); align-items: flex-start; min-width: 0; }
.node { flex: none; display: grid; place-items: center; width: 2rem; height: 2rem; border-radius: 50%; background: var(--surface-2); border: 1px solid var(--border-strong); color: var(--text-2); position: relative; z-index: 1; }
.txt { display: grid; gap: 1px; min-width: 0; padding-top: 0.3rem; }
.lb { font-size: var(--fs-s); font-weight: 600; }
.ht { font-size: var(--fs-xs); color: var(--text-2); }
.st-todo .lb { color: var(--text-2); font-weight: 500; }
.st-done .node { background: var(--ok); border-color: var(--ok); color: var(--surface); }
.st-current .node { background: var(--accent-fill); border-color: var(--accent-fill); color: var(--on-accent); box-shadow: 0 0 0 4px color-mix(in srgb, var(--accent) 22%, transparent); }
.st-failed .node { background: var(--danger); border-color: var(--danger); color: var(--surface); }
.st-failed .lb { color: var(--danger); }
.tone-danger.st-todo .node { background: color-mix(in srgb, var(--danger) 12%, var(--surface)); border-color: var(--danger); color: var(--danger); }
.tone-danger.st-todo .lb { color: var(--danger); font-weight: 600; }
@media (prefers-reduced-motion: no-preference) { .st-current .node { animation: glow 1.8s ease-in-out infinite; } }
@keyframes glow { 50% { box-shadow: 0 0 0 7px color-mix(in srgb, var(--accent) 8%, transparent); } }
/* vertical connector */
li:not(:last-child)::after { content: ''; position: absolute; left: 1rem; top: 2rem; bottom: calc(var(--sp-3) * -1); width: 2px; margin-left: -1px; background: var(--border-strong); }
li.st-done:not(:last-child)::after { background: var(--ok); }
@media (min-width: 640px) {
  .how:not(.vertical) { grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: var(--sp-2); }
  .how:not(.vertical) li { flex-direction: column; align-items: center; text-align: center; gap: var(--sp-2); }
  .how:not(.vertical) .txt { padding-top: 0; justify-items: center; }
  .how:not(.vertical) li:not(:last-child)::after { left: calc(50% + 1.25rem); right: calc(-50% + 1.25rem); top: 1rem; bottom: auto; width: auto; height: 2px; margin: -1px 0 0; }
}
</style>
