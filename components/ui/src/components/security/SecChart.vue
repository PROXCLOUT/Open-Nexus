<script setup lang="ts">
import { computed } from 'vue'

/**
 * Small accessible chart for security measurements (line or grouped bars). Pure SVG with the design tokens `--series-1..6`.
 * Always renders a visually hidden table with the same numbers (`caption`) so screen readers and tests get the values.
 */
export interface ChartSeries { label: string; values: number[] }
const props = withDefaults(defineProps<{ labels: string[]; series: ChartSeries[]; kind?: 'line' | 'bar'; height?: number; caption: string; empty?: string }>(), { kind: 'line', height: 140, empty: '' })

const W = 600
const pad = { l: 34, r: 8, t: 8, b: 20 }
const max = computed(() => Math.max(1, ...props.series.flatMap((s) => s.values)))
const n = computed(() => Math.max(1, props.labels.length))
const x = (i: number) => pad.l + (props.kind === 'bar' ? (i + 0.5) * ((W - pad.l - pad.r) / n.value) : n.value === 1 ? (W - pad.l - pad.r) / 2 : (i * (W - pad.l - pad.r)) / (n.value - 1))
const y = (v: number) => props.height - pad.b - (v / max.value) * (props.height - pad.t - pad.b)
const paths = computed(() => props.series.map((s) => s.values.map((v, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)} ${y(v).toFixed(1)}`).join(' ')))
const barW = computed(() => Math.max(2, (((W - pad.l - pad.r) / n.value) * 0.7) / props.series.length))
const ticks = computed(() => [0, 0.5, 1].map((f) => ({ v: Math.round(max.value * f), y: y(max.value * f) })))
const every = computed(() => Math.max(1, Math.ceil(n.value / 6)))
const hasData = computed(() => props.labels.length > 0 && props.series.some((s) => s.values.some((v) => v > 0)))
</script>

<template>
  <figure class="chart">
    <svg v-if="hasData" :viewBox="`0 0 ${W} ${height}`" role="img" :aria-label="caption" preserveAspectRatio="none">
      <g v-for="tk in ticks" :key="tk.v">
        <line :x1="pad.l" :x2="W - pad.r" :y1="tk.y" :y2="tk.y" class="grid" />
        <text :x="pad.l - 6" :y="tk.y + 4" class="tick" text-anchor="end">{{ tk.v }}</text>
      </g>
      <template v-if="kind === 'line'">
        <path v-for="(d, i) in paths" :key="i" :d="d" class="line" :style="{ stroke: `var(--series-${(i % 6) + 1})` }" />
      </template>
      <template v-else>
        <g v-for="(s, si) in series" :key="si">
          <rect v-for="(v, i) in s.values" :key="i" :x="x(i) - (barW * series.length) / 2 + si * barW" :y="y(v)" :width="barW" :height="Math.max(0, height - pad.b - y(v))" rx="2" :style="{ fill: `var(--series-${(si % 6) + 1})` }" />
        </g>
      </template>
      <text v-for="(l, i) in labels" v-show="i % every === 0" :key="l + i" :x="x(i)" :y="height - 5" class="tick" text-anchor="middle">{{ l }}</text>
    </svg>
    <p v-else class="empty">{{ empty }}</p>
    <ul v-if="series.length > 1 && hasData" class="legend">
      <li v-for="(s, i) in series" :key="s.label"><span class="sw" :style="{ background: `var(--series-${(i % 6) + 1})` }" aria-hidden="true" />{{ s.label }}</li>
    </ul>
    <table class="sr-only">
      <caption>{{ caption }}</caption>
      <thead><tr><th scope="col" /><th v-for="s in series" :key="s.label" scope="col">{{ s.label }}</th></tr></thead>
      <tbody><tr v-for="(l, i) in labels" :key="l + i"><th scope="row">{{ l }}</th><td v-for="s in series" :key="s.label">{{ s.values[i] }}</td></tr></tbody>
    </table>
  </figure>
</template>

<style scoped>
.chart { margin: 0; position: relative; overflow: hidden; }
svg { width: 100%; height: auto; display: block; }
.grid { stroke: var(--border); stroke-width: 1; }
.tick { fill: var(--text-2); font-size: 11px; font-variant-numeric: tabular-nums; }
.line { fill: none; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.legend { display: flex; flex-wrap: wrap; gap: var(--sp-3); list-style: none; padding: 0; margin: var(--sp-2) 0 0; font-size: var(--fs-sm); color: var(--text-2); }
.sw { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; }
.empty { color: var(--text-2); margin: 0; padding: var(--sp-4) 0; }
.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
