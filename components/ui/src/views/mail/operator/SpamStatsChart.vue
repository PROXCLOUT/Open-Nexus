<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { maxDayTotal, spamTotals, type SpamDay } from '@/utils/mailadmin'

/** Gestapelte Saeulen je Tag (Ham, Spam, Viren) als Inline-SVG; Datentabelle als Alternative zum Bild. */
const props = defineProps<{ days: SpamDay[] }>()
const { t, d, n } = useI18n()

const W = 640
const H = 200
const PAD = { l: 36, r: 8, t: 8, b: 22 }

const max = computed(() => Math.max(1, maxDayTotal(props.days)))
const bw = computed(() => (W - PAD.l - PAD.r) / Math.max(1, props.days.length))
const y = (v: number) => PAD.t + (H - PAD.t - PAD.b) * (1 - v / max.value)
const bars = computed(() => props.days.map((day, i) => {
  const x = PAD.l + i * bw.value + bw.value * 0.15
  const w = bw.value * 0.7
  let acc = 0
  const seg = (v: number, cls: string) => { const r = { cls, x, w, y: y(acc + v), h: Math.max(0, y(acc) - y(acc + v)) }; acc += v; return r }
  return { day, x, w, segs: [seg(day.ham, 's1'), seg(day.spam, 's2'), seg(day.virus, 's3')].filter((s) => s.h > 0) }
}))
const ticks = computed(() => [0, 0.5, 1].map((f) => ({ v: Math.round(max.value * f), y: y(max.value * f) })))
const step = computed(() => Math.max(1, Math.ceil(props.days.length / 8)))
const dayLabel = (iso: string) => d(new Date(`${iso}T12:00:00`), { month: 'numeric', day: 'numeric' } as never)
const totals = computed(() => spamTotals(props.days))
const summary = computed(() => t('mailadmin.spam.chart_label', { days: props.days.length, spam: totals.value.spam, virus: totals.value.virus, ham: totals.value.ham }))
</script>

<template>
  <figure class="chart">
    <svg :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="summary" class="svg">
      <g v-for="tk in ticks" :key="tk.y">
        <line :x1="PAD.l" :x2="W - PAD.r" :y1="tk.y" :y2="tk.y" class="grid" />
        <text :x="PAD.l - 6" :y="tk.y + 4" class="tick" text-anchor="end">{{ n(tk.v) }}</text>
      </g>
      <g v-for="(b, i) in bars" :key="b.day.date">
        <rect v-for="s in b.segs" :key="s.cls" :x="s.x" :y="s.y" :width="s.w" :height="s.h" :class="s.cls" rx="1.5" />
        <text v-if="i % step === 0" :x="b.x + b.w / 2" :y="H - 6" class="tick" text-anchor="middle">{{ dayLabel(b.day.date) }}</text>
      </g>
    </svg>
    <ul class="legend">
      <li><span class="sw s1" aria-hidden="true" />{{ t('mailadmin.spam.ham') }}</li>
      <li><span class="sw s2" aria-hidden="true" />{{ t('mailadmin.spam.spam') }}</li>
      <li><span class="sw s3" aria-hidden="true" />{{ t('mailadmin.spam.virus') }}</li>
    </ul>
    <details class="data">
      <summary>{{ t('mailadmin.spam.show_table') }}</summary>
      <table>
        <caption class="sr-only">{{ t('mailadmin.spam.table_caption') }}</caption>
        <thead><tr><th scope="col">{{ t('mailadmin.spam.date') }}</th><th scope="col">{{ t('mailadmin.spam.ham') }}</th><th scope="col">{{ t('mailadmin.spam.spam') }}</th><th scope="col">{{ t('mailadmin.spam.virus') }}</th></tr></thead>
        <tbody><tr v-for="day in days" :key="day.date"><th scope="row">{{ day.date }}</th><td>{{ n(day.ham) }}</td><td>{{ n(day.spam) }}</td><td>{{ n(day.virus) }}</td></tr></tbody>
      </table>
    </details>
  </figure>
</template>

<style scoped>
.chart { margin: 0; display: grid; gap: var(--sp-2); }
.svg { width: 100%; height: auto; display: block; }
.grid { stroke: var(--border); stroke-width: 1; }
.tick { fill: var(--text-3); font-size: 11px; font-variant-numeric: tabular-nums; }
.s1 { fill: var(--series-1); background: var(--series-1); }
.s2 { fill: var(--series-2); background: var(--series-2); }
.s3 { fill: var(--series-3); background: var(--series-3); }
.legend { display: flex; gap: var(--sp-4); list-style: none; margin: 0; padding: 0; color: var(--text-2); font-size: var(--fs-s); }
.legend li { display: inline-flex; align-items: center; gap: var(--sp-2); }
.sw { width: 0.8rem; height: 0.8rem; border-radius: 3px; display: inline-block; }
.data summary { cursor: pointer; color: var(--text-2); font-size: var(--fs-s); }
.data table { border-collapse: collapse; margin-top: var(--sp-2); font-size: var(--fs-s); font-variant-numeric: tabular-nums; }
.data th, .data td { padding: 0.2rem var(--sp-3); text-align: right; border-bottom: 1px solid var(--border); }
.data th[scope="row"], .data thead th:first-child { text-align: left; }
</style>
