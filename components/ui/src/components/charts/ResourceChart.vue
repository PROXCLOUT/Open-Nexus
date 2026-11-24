<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatMetric, type Point } from '@/utils/metrics'

/**
 * Time-series line with soft area, 3 grid lines, optional limit/threshold lines, gaps for `null`, and scrubbing: pointer, touch or arrow keys
 * move a crosshair that reports the point (`scrub`) and shows a tooltip. Dependency-free SVG; the server already downsampled (LTTB), so
 * every point is drawn. One series per chart: no legend, the card around it names it.
 */
const props = withDefaults(defineProps<{
  points: Point[]
  unit: string
  label: string
  /** Effective limit in `unit` (dashed line) */
  limit?: number | null
  /** Warn/critical in percent of `limit` */
  warnAtPct?: number
  criticalAtPct?: number
  height?: number
  /** Value axis starts at 0 (default) */
  tone?: 'accent' | 'ok' | 'warn' | 'danger'
  range?: string
}>(), { height: 180, tone: 'accent', limit: null, warnAtPct: undefined, criticalAtPct: undefined, range: '24h' })
const emit = defineEmits<{ scrub: [point: Point | null] }>()

const { t, locale } = useI18n()
const uid = useId().replace(/:/g, '')
const box = ref<HTMLElement | null>(null)
const width = ref(640)
let ro: ResizeObserver | undefined
onMounted(() => {
  if (!box.value) return
  width.value = Math.max(240, box.value.clientWidth)
  if (typeof ResizeObserver !== 'undefined') {
    ro = new ResizeObserver(() => { if (box.value) width.value = Math.max(240, box.value.clientWidth) })
    ro.observe(box.value)
  }
})
onBeforeUnmount(() => ro?.disconnect())

const PAD = { l: 44, r: 12, t: 10, b: 24 }
const real = computed(() => props.points.filter((p): p is [number, number] => p[1] !== null))

/** Round the top of the value axis to a readable number (1, 2, 5, 10 x 10^n; 100 for percent up to 100). */
function niceMax(v: number): number {
  if (v <= 0) return 1
  const p = 10 ** Math.floor(Math.log10(v))
  const f = v / p
  return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p
}
const BYTES_STEPS = (v: number) => { const k = 1024 ** Math.floor(Math.log(Math.max(v, 1)) / Math.log(1024)); return Math.ceil(v / k) * k }
const yMax = computed(() => {
  const top = Math.max(0, ...real.value.map((p) => p[1]), props.limit ?? 0)
  if (props.unit === 'percent') return top <= 100 ? 100 : niceMax(top)
  if (props.unit === 'bytes' || props.unit === 'bytes_per_second') return BYTES_STEPS(top * 1.1)
  return niceMax(top * 1.1)
})
const x0 = computed(() => props.points[0]?.[0] ?? 0)
const x1 = computed(() => props.points[props.points.length - 1]?.[0] ?? 1)
const plotW = computed(() => width.value - PAD.l - PAD.r)
const plotH = computed(() => props.height - PAD.t - PAD.b)
const X = (t0: number) => PAD.l + ((t0 - x0.value) / Math.max(1, x1.value - x0.value)) * plotW.value
const Y = (v: number) => PAD.t + plotH.value - (Math.min(v, yMax.value) / yMax.value) * plotH.value

/** Line segments, split at gaps (`null`) */
const segments = computed(() => {
  const out: [number, number][][] = [[]]
  for (const [ts, v] of props.points) {
    if (v === null) { if (out[out.length - 1].length) out.push([]); continue }
    out[out.length - 1].push([X(ts), Y(v)])
  }
  return out.filter((s) => s.length)
})
const line = computed(() => segments.value.map((s) => s.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`).join(' ')).join(' '))
const area = computed(() => segments.value.filter((s) => s.length > 1).map((s) => `${s.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`).join(' ')} L${s[s.length - 1][0].toFixed(1)} ${PAD.t + plotH.value} L${s[0][0].toFixed(1)} ${PAD.t + plotH.value} Z`).join(' '))

const grid = computed(() => [0, 0.5, 1].map((f) => ({ y: Y(yMax.value * f), text: formatMetric(yMax.value * f, props.unit, locale.value) })))
const lines = computed(() => {
  const out: { y: number; cls: string; text: string }[] = []
  if (props.limit && props.unit !== 'percent') out.push({ y: Y(props.limit), cls: 'lim', text: t('chart.limit') })
  if (props.limit && props.warnAtPct) out.push({ y: Y((props.limit * props.warnAtPct) / 100), cls: 'warn', text: `${props.warnAtPct} %` })
  if (props.limit && props.criticalAtPct) out.push({ y: Y((props.limit * props.criticalAtPct) / 100), cls: 'crit', text: `${props.criticalAtPct} %` })
  return out.filter((l) => l.y >= PAD.t - 0.5)
})

const timeFmt = computed(() => new Intl.DateTimeFormat(locale.value, props.range === '1h' || props.range === '24h' ? { hour: '2-digit', minute: '2-digit' } : { day: '2-digit', month: '2-digit' }))
const fullFmt = computed(() => new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeStyle: 'short' }))
const ticks = computed(() => [0, 1 / 3, 2 / 3, 1].map((f) => { const ts = x0.value + f * (x1.value - x0.value); return { x: X(ts), text: timeFmt.value.format(new Date(ts * 1000)), anchor: f === 0 ? 'start' : f === 1 ? 'end' : 'middle' } }))

// Scrubbing
const idx = ref<number | null>(null)
const active = computed(() => (idx.value === null ? null : (props.points[idx.value] ?? null)))
const activeX = computed(() => (active.value ? X(active.value[0]) : 0))
const activeY = computed(() => (active.value && active.value[1] !== null ? Y(active.value[1]) : null))
watch(active, (p) => emit('scrub', p && p[1] !== null ? p : null))
watch(() => props.points, () => { idx.value = null })

function nearest(clientX: number): number | null {
  if (!box.value || !props.points.length) return null
  const rect = box.value.getBoundingClientRect()
  const ts = x0.value + ((clientX - rect.left - PAD.l) / plotW.value) * (x1.value - x0.value)
  let best = 0
  let dist = Infinity
  props.points.forEach(([p, v], i) => { const d = Math.abs(p - ts); if (v !== null && d < dist) { dist = d; best = i } })
  return dist === Infinity ? null : best
}
const onMove = (e: PointerEvent) => { idx.value = nearest(e.clientX) }
const onLeave = () => { idx.value = null }
function onKey(e: KeyboardEvent) {
  const step = e.key === 'ArrowLeft' ? -1 : e.key === 'ArrowRight' ? 1 : 0
  if (e.key === 'Escape') { idx.value = null; return }
  if (!step || !props.points.length) return
  e.preventDefault()
  let i = idx.value ?? props.points.length - 1
  do { i += step } while (i >= 0 && i < props.points.length && props.points[i][1] === null)
  if (i >= 0 && i < props.points.length) idx.value = i
}

const summary = computed(() => {
  const v = real.value.map((p) => p[1])
  if (!v.length) return t('chart.no_data', { label: props.label })
  return t('chart.summary', { label: props.label, min: formatMetric(Math.min(...v), props.unit, locale.value), max: formatMetric(Math.max(...v), props.unit, locale.value), last: formatMetric(v[v.length - 1], props.unit, locale.value) })
})
const tipLeft = computed(() => `${Math.min(Math.max(activeX.value, 70), width.value - 70)}px`)
</script>

<template>
  <div ref="box" class="rc" :class="`tone-${tone}`" :style="{ height: `${height}px` }">
    <svg
      class="svg" :viewBox="`0 0 ${width} ${height}`" :width="width" :height="height" role="img" :aria-label="summary" tabindex="0"
      @pointermove="onMove" @pointerdown="onMove" @pointerleave="onLeave" @keydown="onKey" @blur="onLeave"
    >
      <defs>
        <linearGradient :id="`g${uid}`" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stop-color="var(--c)" stop-opacity="0.22" />
          <stop offset="1" stop-color="var(--c)" stop-opacity="0" />
        </linearGradient>
      </defs>
      <g class="grid">
        <g v-for="g in grid" :key="g.y">
          <line :x1="PAD.l" :x2="width - PAD.r" :y1="g.y" :y2="g.y" />
          <text :x="PAD.l - 6" :y="g.y + 4" text-anchor="end">{{ g.text }}</text>
        </g>
      </g>
      <g v-for="l in lines" :key="l.cls + l.y" :class="['ref', l.cls]">
        <line :x1="PAD.l" :x2="width - PAD.r" :y1="l.y" :y2="l.y" />
        <text :x="width - PAD.r - 2" :y="l.y - 3" text-anchor="end">{{ l.text }}</text>
      </g>
      <g class="xt">
        <text v-for="tk in ticks" :key="tk.x" :x="tk.x" :y="height - 6" :text-anchor="tk.anchor">{{ tk.text }}</text>
      </g>
      <path v-if="area" :d="area" :fill="`url(#g${uid})`" />
      <path :d="line" class="line" />
      <g v-if="active && activeY !== null" class="cross">
        <line :x1="activeX" :x2="activeX" :y1="PAD.t" :y2="PAD.t + plotH" />
        <circle :cx="activeX" :cy="activeY" r="4.5" />
      </g>
    </svg>
    <div v-if="active && active[1] !== null" class="tip" :style="{ left: tipLeft }" role="status">
      <strong class="mono">{{ formatMetric(active[1], unit, locale) }}</strong>
      <span>{{ fullFmt.format(new Date(active[0] * 1000)) }}</span>
    </div>
    <p v-if="!real.length" class="empty small muted">{{ t('chart.empty') }}</p>
  </div>
</template>

<style scoped>
.rc { position: relative; --c: var(--series-1); width: 100%; min-width: 0; }
.tone-ok { --c: var(--ok); }
.tone-warn { --c: var(--warn); }
.tone-danger { --c: var(--danger); }
.svg { display: block; max-width: 100%; touch-action: pan-y; cursor: crosshair; border-radius: var(--radius); }
.svg:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.line { fill: none; stroke: var(--c); stroke-width: 2; stroke-linejoin: round; stroke-linecap: round; }
.grid line { stroke: var(--border); stroke-width: 1; }
.grid text, .xt text { fill: var(--text-3); font-size: 11px; font-variant-numeric: tabular-nums; }
.ref line { stroke-width: 1; stroke-dasharray: 4 4; }
.ref text { font-size: 10px; font-weight: 600; }
.ref.lim line { stroke: var(--text-3); } .ref.lim text { fill: var(--text-2); }
.ref.warn line { stroke: var(--warn); } .ref.warn text { fill: var(--warn); }
.ref.crit line { stroke: var(--danger); } .ref.crit text { fill: var(--danger); }
.cross line { stroke: var(--text-2); stroke-width: 1; }
.cross circle { fill: var(--c); stroke: var(--surface); stroke-width: 2.5; }
.tip { position: absolute; top: 0; transform: translate(-50%, -2px); display: grid; gap: 1px; padding: 0.3rem 0.55rem; border-radius: var(--radius); background: var(--surface); border: 1px solid var(--border-strong, var(--border)); box-shadow: var(--shadow-2, var(--shadow-1)); font-size: var(--fs-xs); color: var(--text-2); pointer-events: none; white-space: nowrap; }
.tip strong { color: var(--text); font-size: var(--fs-s); }
.empty { position: absolute; inset: 0; display: grid; place-items: center; margin: 0; pointer-events: none; }
</style>
