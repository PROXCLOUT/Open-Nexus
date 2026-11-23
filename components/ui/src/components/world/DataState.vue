<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Clock, FlaskConical, TriangleAlert } from 'lucide-vue-next'
import type { Source } from './data/model'

/** Wraps a widget: "Daten folgen" while the endpoint answers 501, an error with retry, a loading line, and a visible "Demo-Daten" marker. */
const props = defineProps<{ source: Source; title?: string; compact?: boolean; empty?: boolean }>()
const emit = defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <div class="ds" :class="{ compact }">
    <span v-if="source === 'demo'" class="demo" role="note"><FlaskConical :size="12" aria-hidden="true" />{{ t('cc.demo.badge') }}</span>
    <div v-if="source === 'pending'" class="state" role="status">
      <Clock :size="compact ? 16 : 22" aria-hidden="true" />
      <strong>{{ t('cc.pending.title') }}</strong>
      <span v-if="!compact">{{ t('cc.pending.text') }}</span>
    </div>
    <div v-else-if="source === 'error'" class="state err" role="alert">
      <TriangleAlert :size="compact ? 16 : 22" aria-hidden="true" />
      <strong>{{ t('cc.error.title') }}</strong>
      <button type="button" class="retry" @click="emit('retry')">{{ t('common.retry') }}</button>
    </div>
    <div v-else-if="source === 'loading'" class="state" role="status"><span class="spin" aria-hidden="true" />{{ t('world.loading') }}</div>
    <div v-else-if="props.empty" class="state" role="status">{{ t('cc.empty') }}</div>
    <slot v-else />
  </div>
</template>

<style scoped>
.ds { position: relative; min-width: 0; }
.demo { display: inline-flex; align-items: center; gap: 4px; padding: 1px 8px; margin-bottom: var(--sp-2); border: 1px dashed var(--warn); border-radius: 999px; color: var(--warn); font-size: var(--fs-xs); font-weight: 650; }
.state { display: grid; justify-items: center; gap: var(--sp-2); padding: var(--sp-5); text-align: center; color: var(--text-2); font-size: var(--fs-s); }
.compact .state { grid-auto-flow: column; justify-content: start; align-items: center; padding: var(--sp-2) 0; text-align: left; }
.state strong { color: var(--text); }
.state.err { color: var(--danger); }
.retry { min-height: var(--control-h); padding: 0 var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: none; color: var(--text); font: inherit; cursor: pointer; }
.retry:focus-visible { outline: 2px solid var(--focus); }
.spin { width: 14px; height: 14px; border: 2px solid var(--border-strong); border-top-color: var(--accent); border-radius: 50%; }
@media (prefers-reduced-motion: no-preference) { .spin { animation: sp 0.8s linear infinite; } }
@keyframes sp { to { transform: rotate(360deg); } }
</style>
