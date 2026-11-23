<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Table2, BarChart3 } from 'lucide-vue-next'
import { formatCount } from '@/utils/format'

/**
 * Horizontal stacked bars: one row per entity, two series (tokens in / tokens out).
 * Marks: <= 24px, 2px surface gap between segments, 4px rounded outer data end. Legend always shown for two series,
 * hover/focus tooltip per row, and a table view as the accessible alternative.
 */
export interface UsageRow { id: string; label: string; a: number; b: number; extra?: string }
const props = defineProps<{ rows: UsageRow[]; aLabel: string; bLabel: string; label: string; unit?: string }>()
const { t } = useI18n()

const tableView = ref(false)
const hover = ref<string | null>(null)
const max = computed(() => Math.max(1, ...props.rows.map((r) => r.a + r.b)))
const pct = (v: number) => (v / max.value) * 100
const ticks = computed(() => [0, 0.5, 1].map((f) => Math.round(max.value * f)))
const active = computed(() => props.rows.find((r) => r.id === hover.value))
const nameOf = (r: UsageRow) => t('ai.usage.row_summary', { name: r.label, a: formatCount(r.a), b: formatCount(r.b), aLabel: props.aLabel, bLabel: props.bLabel })
</script>

<template>
  <figure class="fig">
    <figcaption class="cap">
      <span class="legend" aria-hidden="false">
        <span class="key"><i class="sw s1" aria-hidden="true" />{{ aLabel }}</span>
        <span class="key"><i class="sw s2" aria-hidden="true" />{{ bLabel }}</span>
      </span>
      <button type="button" class="tv" :aria-pressed="tableView" @click="tableView = !tableView">
        <component :is="tableView ? BarChart3 : Table2" :size="14" aria-hidden="true" /> {{ tableView ? t('chart.show_chart') : t('chart.show_table') }}
      </button>
    </figcaption>

    <table v-if="tableView" class="tbl">
      <caption class="sr-only">{{ label }}</caption>
      <thead><tr><th scope="col">{{ t('ai.usage.model') }}</th><th scope="col" class="num">{{ aLabel }}</th><th scope="col" class="num">{{ bLabel }}</th></tr></thead>
      <tbody><tr v-for="r in rows" :key="r.id"><th scope="row">{{ r.label }}</th><td class="num tabular">{{ r.a }}</td><td class="num tabular">{{ r.b }}</td></tr></tbody>
    </table>

    <div v-else class="chart" role="group" :aria-label="label">
      <div v-for="r in rows" :key="r.id" class="row-b" tabindex="0" role="img" :aria-label="nameOf(r)" @mouseenter="hover = r.id" @mouseleave="hover = null" @focus="hover = r.id" @blur="hover = null">
        <span class="name truncate">{{ r.label }}</span>
        <span class="track">
          <span v-if="r.a > 0" class="seg s1" :style="{ width: `${pct(r.a)}%` }" />
          <span v-if="r.b > 0" class="seg s2" :style="{ width: `${pct(r.b)}%` }" />
        </span>
        <span class="tot tabular">{{ formatCount(r.a + r.b) }}</span>
      </div>
      <div class="axis" aria-hidden="true"><span v-for="(tk, i) in ticks" :key="i" class="tick tabular">{{ formatCount(tk) }}</span></div>
      <div v-if="active" class="tip" role="status">
        <strong>{{ active.label }}</strong>
        <span>{{ aLabel }}: {{ formatCount(active.a) }}</span>
        <span>{{ bLabel }}: {{ formatCount(active.b) }}</span>
        <span v-if="active.extra" class="small">{{ active.extra }}</span>
      </div>
    </div>
  </figure>
</template>

<style scoped>
.fig { margin: 0; display: grid; gap: var(--sp-3); position: relative; }
.cap { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); flex-wrap: wrap; }
.legend { display: flex; gap: var(--sp-4); flex-wrap: wrap; }
.key { display: inline-flex; align-items: center; gap: 0.4rem; color: var(--text-2); font-size: var(--fs-s); }
.sw { width: 10px; height: 10px; border-radius: 3px; display: inline-block; }
.s1 { background: var(--series-1); }
.s2 { background: var(--series-2); }
.tv { display: inline-flex; gap: 0.3rem; align-items: center; min-height: 2rem; padding: 0 var(--sp-2); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); cursor: pointer; font-size: var(--fs-s); color: var(--text-2); }
.chart { display: grid; gap: 6px; }
.row-b { display: grid; grid-template-columns: minmax(5rem, 12rem) 1fr auto; align-items: center; gap: var(--sp-3); min-height: 2rem; padding: 2px 4px; border-radius: var(--radius-s); }
.row-b:hover, .row-b:focus-visible { background: var(--surface-2); }
.name { color: var(--text); font-size: var(--fs-s); }
.track { display: flex; gap: 2px; height: 20px; background: transparent; }
.seg { height: 100%; min-width: 2px; }
.seg.s1 { border-radius: 0 0 0 0; }
.seg:first-child { border-radius: 2px 0 0 2px; }
.seg:last-child { border-radius: 0 4px 4px 0; }
.seg:only-child { border-radius: 2px 4px 4px 2px; }
.tot { color: var(--text); font-weight: 600; font-size: var(--fs-s); min-width: 3rem; text-align: right; }
.axis { display: grid; grid-template-columns: repeat(3, 1fr); margin-left: calc(min(12rem, 30%) + var(--sp-3)); margin-right: 3.75rem; border-top: 1px solid var(--viz-grid); }
.tick { color: var(--text-3); font-size: 0.72rem; padding-top: 2px; }
.tick:nth-child(2) { text-align: center; }
.tick:last-child { text-align: right; }
.tip { display: grid; gap: 2px; justify-self: start; padding: var(--sp-2) var(--sp-3); background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius); box-shadow: var(--shadow-2); font-size: var(--fs-s); }
.tbl { border-collapse: collapse; width: 100%; font-size: var(--fs-s); }
.tbl th, .tbl td { padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); text-align: left; }
.tbl .num { text-align: right; }
@media (max-width: 520px) { .row-b { grid-template-columns: 1fr auto; } .row-b .track { grid-column: 1 / -1; order: 3; } .axis { margin-left: 0; margin-right: 0; } }
</style>
