<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Table2, BarChart3 } from 'lucide-vue-next'
import { formatCount } from '@/utils/format'

/**
 * Vertical stacked bars per day (three series), colours from the shared `--series-*` tokens, 2px gap between segments,
 * legend always shown, hover/focus text per day and a data table as the accessible alternative.
 */
export interface StackDay { date: string; a: number; b: number; c: number }
const props = defineProps<{ days: StackDay[]; aLabel: string; bLabel: string; cLabel: string; label: string }>()
const { t } = useI18n()

const W = 560
const H = 160
const PAD = { l: 34, r: 8, t: 8, b: 22 }
const tableView = ref(false)
const hover = ref<number | null>(null)

const max = computed(() => Math.max(1, ...props.days.map((d) => d.a + d.b + d.c)))
const innerW = W - PAD.l - PAD.r
const innerH = H - PAD.t - PAD.b
const step = computed(() => innerW / Math.max(1, props.days.length))
const barW = computed(() => Math.min(28, Math.max(3, step.value * 0.7)))
const y = (v: number) => (v / max.value) * innerH

const bars = computed(() => props.days.map((d, i) => {
  const x = PAD.l + i * step.value + (step.value - barW.value) / 2
  let top = PAD.t + innerH
  const seg = (v: number, cls: string) => {
    const h = v > 0 ? Math.max(1, y(v) - 2) : 0
    top -= v > 0 ? y(v) : 0
    return { cls, y: top + (v > 0 ? 2 : 0), h }
  }
  return { i, x, date: d.date, segs: [seg(d.a, 'a'), seg(d.b, 'b'), seg(d.c, 'c')] }
}))
const ticks = computed(() => [0, 0.5, 1].map((f) => ({ v: Math.round(max.value * f), y: PAD.t + innerH - innerH * f })))
const labelEvery = computed(() => Math.ceil(props.days.length / 7))
const short = (iso: string) => iso.slice(5)
const summary = (d: StackDay) => t('mail.spam.stats.day_summary', { date: d.date, a: formatCount(d.a), b: formatCount(d.b), c: formatCount(d.c), aLabel: props.aLabel, bLabel: props.bLabel, cLabel: props.cLabel })
const active = computed(() => (hover.value === null ? null : props.days[hover.value] ?? null))
</script>

<template>
  <figure class="stacked">
    <div class="top">
      <ul class="legend plain" :aria-label="t('mail.spam.stats.legend')">
        <li><span class="sw a" aria-hidden="true" />{{ aLabel }}</li>
        <li><span class="sw b" aria-hidden="true" />{{ bLabel }}</li>
        <li><span class="sw c" aria-hidden="true" />{{ cLabel }}</li>
      </ul>
      <button type="button" class="toggle" :aria-pressed="tableView" @click="tableView = !tableView">
        <component :is="tableView ? BarChart3 : Table2" :size="14" aria-hidden="true" /> {{ tableView ? t('mail.spam.stats.show_chart') : t('mail.spam.stats.show_table') }}
      </button>
    </div>
    <div v-if="!tableView">
      <svg class="chart" :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="label" preserveAspectRatio="xMidYMid meet">
        <g v-for="tk in ticks" :key="tk.y">
          <line :x1="PAD.l" :x2="W - PAD.r" :y1="tk.y" :y2="tk.y" class="grid" />
          <text :x="PAD.l - 6" :y="tk.y + 3" class="axis" text-anchor="end">{{ formatCount(tk.v) }}</text>
        </g>
        <g v-for="b in bars" :key="b.i" class="bar" tabindex="0" :aria-label="summary(days[b.i])" @mouseenter="hover = b.i" @mouseleave="hover = null" @focus="hover = b.i" @blur="hover = null">
          <rect :x="b.x - 2" :y="PAD.t" :width="barW + 4" :height="innerH" class="hit" />
          <rect v-for="s in b.segs" :key="s.cls" :x="b.x" :y="s.y" :width="barW" :height="s.h" rx="2" :class="`seg ${s.cls}`" />
          <text v-if="b.i % labelEvery === 0" :x="b.x + barW / 2" :y="H - 6" class="axis" text-anchor="middle">{{ short(b.date) }}</text>
        </g>
      </svg>
      <p class="tip small" role="status" aria-live="polite">{{ active ? summary(active) : ' ' }}</p>
    </div>
    <div v-else class="tbl">
      <table>
        <caption class="sr-only">{{ label }}</caption>
        <thead><tr><th scope="col">{{ t('mail.spam.stats.date') }}</th><th scope="col" class="end">{{ aLabel }}</th><th scope="col" class="end">{{ bLabel }}</th><th scope="col" class="end">{{ cLabel }}</th></tr></thead>
        <tbody>
          <tr v-for="d in days" :key="d.date"><th scope="row">{{ d.date }}</th><td class="end">{{ formatCount(d.a) }}</td><td class="end">{{ formatCount(d.b) }}</td><td class="end">{{ formatCount(d.c) }}</td></tr>
        </tbody>
      </table>
    </div>
  </figure>
</template>

<style scoped>
.stacked { margin: 0; display: grid; gap: var(--sp-2); }
.top { display: flex; flex-wrap: wrap; gap: var(--sp-3); justify-content: space-between; align-items: center; }
.legend { display: flex; flex-wrap: wrap; gap: var(--sp-4); margin: 0; padding: 0; font-size: var(--fs-s); }
.legend li { display: inline-flex; align-items: center; gap: var(--sp-2); }
.sw { width: 0.75rem; height: 0.75rem; border-radius: 3px; }
.a, .seg.a { fill: var(--series-1); background: var(--series-1); }
.b, .seg.b { fill: var(--series-2); background: var(--series-2); }
.c, .seg.c { fill: var(--danger); background: var(--danger); }
.toggle { display: inline-flex; align-items: center; gap: var(--sp-1); min-height: var(--touch); padding: 0 var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: transparent; color: var(--text-2); font: inherit; font-size: var(--fs-s); cursor: pointer; }
.toggle:hover { color: var(--text); border-color: var(--border-strong); }
.chart { width: 100%; height: auto; display: block; overflow: visible; }
.grid { stroke: var(--border); stroke-width: 1; }
.axis { fill: var(--text-3); font-size: 10px; }
.hit { fill: transparent; }
.bar:focus-visible { outline: none; }
.bar:focus-visible .hit, .bar:hover .hit { fill: var(--accent-soft); }
.tip { margin: 0; min-height: 1.4em; color: var(--text-2); }
.tbl { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; font-size: var(--fs-s); font-variant-numeric: tabular-nums; }
th, td { padding: var(--sp-1) var(--sp-3); border-bottom: 1px solid var(--border); text-align: left; }
.end { text-align: right; }
</style>
