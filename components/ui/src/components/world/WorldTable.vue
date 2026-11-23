<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TopoEdge, TopoNode } from '@/composables/useTopology'
import { STATUS_GLYPH } from './meta'

const props = defineProps<{ rows: { node: TopoNode; depth: number }[]; edges: TopoEdge[]; focusId: string | null }>()
const emit = defineEmits<{ focus: [id: string] }>()
const { t } = useI18n()

const degree = computed(() => {
  const m = new Map<string, number>()
  for (const e of props.edges) { m.set(e.from, (m.get(e.from) ?? 0) + 1); m.set(e.to, (m.get(e.to) ?? 0) + 1) }
  return m
})
</script>

<template>
  <div class="wrap">
    <table>
      <caption>{{ t('world.table.caption') }}</caption>
      <thead>
        <tr><th scope="col">{{ t('world.table.name') }}</th><th scope="col">{{ t('world.table.type') }}</th><th scope="col">{{ t('world.table.status') }}</th><th scope="col" class="num">{{ t('world.table.connections') }}</th></tr>
      </thead>
      <tbody>
        <tr v-for="r in rows" :key="r.node.id" :class="{ cur: focusId === r.node.id }" :aria-current="focusId === r.node.id ? 'true' : undefined">
          <th scope="row" :style="{ paddingInlineStart: `${0.75 + r.depth * 1.25}rem` }">
            <button type="button" @click="emit('focus', r.node.id)">{{ r.node.label }}</button>
          </th>
          <td>{{ t(`world.type.${r.node.type}`) }}</td>
          <td>
            <span class="st" :class="`s-${r.node.status}`">
              <svg viewBox="-8 -8 16 16" width="16" height="16" aria-hidden="true"><circle r="6.5" /><path :d="STATUS_GLYPH[r.node.status]" /></svg>
              {{ t(`world.status.${r.node.status}`) }}
            </span>
          </td>
          <td class="num">{{ degree.get(r.node.id) ?? 0 }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.wrap { height: 100%; overflow: auto; background: var(--w-canvas); }
table { width: 100%; border-collapse: collapse; color: var(--w-text); font-size: 0.875rem; }
caption { text-align: left; padding: 0.75rem; color: var(--w-text-2); }
th, td { padding: 0.3rem 0.75rem; border-bottom: 1px solid var(--w-line); text-align: left; font-weight: 400; }
thead th { position: sticky; top: 0; background: var(--w-panel-solid); color: var(--w-text-2); font-size: 0.75rem; letter-spacing: 0.06em; text-transform: uppercase; z-index: 1; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
tr.cur { background: var(--w-hover); }
button { min-height: 2.25rem; padding: 0; border: 0; background: none; color: var(--w-text); font: inherit; font-weight: 550; cursor: pointer; text-align: left; }
button:hover { color: var(--w-accent); text-decoration: underline; }
button:focus-visible { outline: 2px solid var(--w-focus); outline-offset: 2px; border-radius: 4px; }
.st { display: inline-flex; align-items: center; gap: 0.4rem; color: var(--c); font-weight: 600; }
.st svg circle { fill: none; stroke: var(--c); stroke-width: 1.3; } .st svg path { fill: none; stroke: var(--c); stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
.s-ok { --c: var(--w-ok); } .s-warning { --c: var(--w-warn); } .s-critical { --c: var(--w-crit); } .s-unknown { --c: var(--w-unknown); }
@media (max-width: 600px) { td:nth-child(2), th:nth-child(2), .num { display: none; } }
</style>
