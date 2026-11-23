<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { S } from '@/api/types'

/** Evidence (log lines, measurements) as monospace text with timestamps. Plain text only: logs are data, never markup. */
defineProps<{ items: S['Evidence'][]; label: string }>()
const { d } = useI18n()
</script>

<template>
  <ul class="plain ev" :aria-label="label" tabindex="0">
    <li v-for="(e, i) in items" :key="i">
      <span class="src">{{ e.source }}</span>
      <time v-if="e.time && !Number.isNaN(Date.parse(e.time))" :datetime="e.time" class="tm">{{ d(new Date(e.time), 'long') }}</time>
      <code class="tx">{{ e.text }}</code>
    </li>
  </ul>
</template>

<style scoped>
.ev { display: grid; gap: 2px; background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); max-height: 14rem; overflow: auto; font-family: var(--mono); font-size: 0.78rem; }
li { display: grid; gap: 0 var(--sp-2); grid-template-columns: auto auto 1fr; align-items: baseline; }
.src { color: var(--text-3); }
.tm { color: var(--text-2); white-space: nowrap; }
.tx { white-space: pre-wrap; overflow-wrap: anywhere; font-size: inherit; }
@media (max-width: 480px) { li { grid-template-columns: 1fr; } }
</style>
