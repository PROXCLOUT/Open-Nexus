<script setup lang="ts">
import { nextTick, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Check } from 'lucide-vue-next'

/** Calm step-by-step frame: progress, a heading that receives focus on every step, and a sticky action bar (safe-area aware on phones). */
const props = defineProps<{ steps: string[]; current: number; title?: string }>()
const { t } = useI18n()
const heading = useTemplateRef<HTMLHeadingElement>('heading')
watch(() => props.current, () => { void nextTick(() => heading.value?.focus()) })
</script>

<template>
  <div class="wiz">
    <ol class="prog" :aria-label="t('cust.wizard.progress')">
      <li v-for="(s, i) in steps" :key="i" :class="{ done: i + 1 < current, now: i + 1 === current }" :aria-current="i + 1 === current ? 'step' : undefined">
        <span class="dot" aria-hidden="true"><Check v-if="i + 1 < current" :size="14" /><template v-else>{{ i + 1 }}</template></span>
        <span class="lbl">{{ s }}</span>
      </li>
    </ol>
    <p class="sr-only" role="status" aria-live="polite">{{ t('common.step', { current, total: steps.length }) }}: {{ steps[current - 1] }}</p>
    <section class="panel">
      <p class="eyebrow" aria-hidden="true">{{ t('common.step', { current, total: steps.length }) }}</p>
      <h2 ref="heading" tabindex="-1">{{ title ?? steps[current - 1] }}</h2>
      <slot />
    </section>
    <div v-if="$slots.actions" class="actions"><slot name="actions" /></div>
  </div>
</template>

<style scoped>
.wiz { display: grid; gap: var(--sp-4); max-width: 44rem; }
.prog { list-style: none; margin: 0; padding: 0; display: flex; gap: var(--sp-2); }
.prog li { flex: 1; display: flex; align-items: center; gap: var(--sp-2); min-width: 0; padding-top: var(--sp-2); border-top: 4px solid var(--surface-3); color: var(--text-2); font-size: var(--fs-s); }
.prog li.done, .prog li.now { border-top-color: var(--accent-fill); }
.prog li.now { color: var(--text); font-weight: 700; }
.dot { flex: none; display: grid; place-items: center; width: 1.5rem; height: 1.5rem; border-radius: 50%; background: var(--surface-3); font-weight: 700; font-size: var(--fs-s); }
.done .dot, .now .dot { background: var(--accent-fill); color: var(--on-accent); }
.lbl { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@media (max-width: 599px) { .prog li:not(.now) .lbl { display: none; } .prog li.now { flex: 3; } }
.panel { display: grid; gap: var(--sp-4); align-content: start; padding: var(--sp-6); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-1); }
.eyebrow { margin: 0; color: var(--text-2); font-size: var(--fs-s); font-weight: 600; }
.panel h2 { font-size: var(--fs-xl); line-height: 1.25; outline: none; margin-top: calc(var(--sp-3) * -1); }
@media (max-width: 480px) { .panel { padding: var(--sp-5) var(--sp-4); } }
.actions { display: flex; justify-content: space-between; gap: var(--sp-3); flex-wrap: wrap; }
@media (max-width: 599px) {
  .actions { position: sticky; bottom: 0; z-index: 2; padding: var(--sp-3) 0 calc(var(--sp-3) + env(safe-area-inset-bottom, 0px)); background: linear-gradient(to top, var(--bg) 75%, transparent); flex-direction: row-reverse; }
  .actions > :deep(*) { flex: 1; min-height: var(--touch); }
  .actions > :deep(span:empty) { display: none; }
}
@media (prefers-reduced-motion: no-preference) { .prog li { transition: border-color 0.25s; } }
</style>
