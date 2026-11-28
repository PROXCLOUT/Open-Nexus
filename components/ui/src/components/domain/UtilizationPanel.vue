<script setup lang="ts">
import { computed, ref, toRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cpu, MemoryStick, HardDrive, ArrowDownUp, Activity, TrendingUp, TrendingDown, Minus, Gauge } from 'lucide-vue-next'
import { useUtilization, type UtilScope } from '@/composables/useUtilization'
import { RANGES, formatMetric, levelFor, type MetricName, type Point, type RangeId } from '@/utils/metrics'
import ResourceChart from '@/components/charts/ResourceChart.vue'
import Sparkline from '@/components/ui/Sparkline.vue'
import Card from '@/components/ui/Card.vue'
import Skeleton from '@/components/ui/Skeleton.vue'

/**
 * Resource graphs for the dashboard and the utilisation page: one card per resource (big number, change since the start of the range,
 * sparkline); the selected one opens as a large scrubbable chart. Range switch 1 h, 24 h, 7 d, 30 d. Live through `/metrics/live`.
 */
const props = withDefaults(defineProps<{
  scope: UtilScope
  ids: string[]
  warnAt?: number
  criticalAt?: number
  /** Ids (services) whose requests are summed; empty = no requests card */
  requestIds?: string[]
  /** Adds the load average card (nodes only) */
  withLoad?: boolean
  title?: string
  height?: number
}>(), { warnAt: 80, criticalAt: 95, requestIds: () => [], withLoad: false, title: undefined, height: 200 })

const { t, locale } = useI18n()
const range = ref<RangeId>('24h')
type CardId = 'cpu' | 'memory' | 'disk' | 'net' | 'requests' | 'load'
const selected = ref<CardId>('cpu')
const NATIVE: MetricName[] = ['cpu', 'memory', 'disk', 'net_in', 'net_out', ...(props.withLoad && props.scope === 'node' ? ['load' as const] : [])]
const main = useUtilization({ scope: props.scope, ids: toRef(() => props.ids) as never, range, metrics: NATIVE, live: true })
const req = useUtilization({ scope: 'service', ids: toRef(() => props.requestIds) as never, range, metrics: ['requests'] })

const ICON = { cpu: Cpu, memory: MemoryStick, disk: HardDrive, net: ArrowDownUp, requests: Activity, load: Gauge } as const
const cards = computed<CardId[]>(() => ['cpu', 'memory', 'disk', 'net', ...(NATIVE.includes('load') ? ['load' as const] : []), ...(props.requestIds.length ? ['requests' as const] : [])])

/** Network is shown as in + out summed into one series */
const net = computed(() => {
  const i = main.series.value.net_in
  const o = main.series.value.net_out
  if (!i && !o) return null
  const pts = (i?.points ?? o!.points).map(([ts, v], k) => [ts, v === null && (o?.points[k]?.[1] ?? null) === null ? null : (v ?? 0) + (o?.points[k]?.[1] ?? 0)] as Point)
  const first = pts.find((p) => p[1] !== null)?.[1] ?? null
  const cur = (i?.current ?? 0) + (o?.current ?? 0)
  return { points: pts, unit: 'bytes_per_second', current: cur, delta: first ? Math.round(((cur - first) / first) * 1000) / 10 : null, capacity: null, absolute: cur }
})
const viewOf = (id: CardId) => (id === 'net' ? net.value : id === 'requests' ? req.series.value.requests ?? null : main.series.value[id] ?? null)
const level = (id: CardId) => { const v = viewOf(id); return v && v.unit === 'percent' ? levelFor(v.current, props.warnAt, props.criticalAt) : 'ok' }
const tone = (id: CardId) => (level(id) === 'critical' ? 'danger' : level(id) === 'warning' ? 'warn' : 'accent')

const big = (id: CardId) => { const v = viewOf(id); return v ? formatMetric(v.current, v.unit, locale.value) : '–' }
const sub = (id: CardId) => {
  const v = viewOf(id)
  if (!v) return ''
  if ('nativeUnit' in v && v.capacity && v.absolute != null && id !== 'cpu') return t('util.of', { used: formatMetric(v.absolute, (v as { nativeUnit: string }).nativeUnit, locale.value), total: formatMetric(v.capacity, (v as { nativeUnit: string }).nativeUnit, locale.value) })
  return ''
}

const scrub = ref<Point | null>(null)
const active = computed(() => selected.value)
const selView = computed(() => viewOf(active.value))
/** Min/avg/max over the measured points; null without any measurement (no "∞ %" in the empty state). */
const stats = computed(() => {
  const v = (selView.value?.points ?? []).filter((p) => p[1] !== null).map((p) => p[1] as number)
  return v.length ? { min: Math.min(...v), max: Math.max(...v), avg: v.reduce((a, b) => a + b, 0) / v.length } : null
})
const shownValue = computed(() => (scrub.value && selView.value ? formatMetric(scrub.value[1], selView.value.unit, locale.value) : big(active.value)))
const when = computed(() => (scrub.value ? new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(scrub.value[0] * 1000)) : t('util.now')))
function pick(id: CardId) { selected.value = id; scrub.value = null }
const loading = computed(() => main.loading.value && !main.ready.value)
</script>

<template>
  <section class="up" :aria-label="title ?? t('util.panel')">
    <header class="top">
      <h2 v-if="title">{{ title }}</h2>
      <div class="right">
        <span v-if="main.live.value !== 'off'" class="mode small"><span class="pulse" aria-hidden="true" /> {{ t(`util.live.${main.live.value}`) }}</span>
        <div class="seg" role="group" :aria-label="t('util.range')">
          <button v-for="r in RANGES" :key="r" type="button" class="r" :aria-pressed="range === r" @click="range = r">{{ t(`util.range_${r}`) }}</button>
        </div>
      </div>
    </header>

    <p v-if="main.error.value && !main.ready.value" class="err" role="alert">{{ t('util.error') }}</p>
    <Skeleton v-else-if="loading" :lines="5" />
    <template v-else>
      <ul class="plain cards">
        <li v-for="id in cards" :key="id">
          <button type="button" class="card" :class="[`lv-${level(id)}`, { on: active === id }]" :aria-pressed="active === id" @click="pick(id)">
            <span class="lab"><component :is="ICON[id]" :size="15" aria-hidden="true" /> {{ t(`util.metric.${id}`) }}</span>
            <span class="num mono">{{ big(id) }}</span>
            <span class="meta small">
              <span v-if="viewOf(id)?.delta != null" class="delta" :class="{ up: (viewOf(id)?.delta ?? 0) > 0, down: (viewOf(id)?.delta ?? 0) < 0 }">
                <TrendingUp v-if="(viewOf(id)?.delta ?? 0) > 0" :size="13" aria-hidden="true" /><TrendingDown v-else-if="(viewOf(id)?.delta ?? 0) < 0" :size="13" aria-hidden="true" /><Minus v-else :size="13" aria-hidden="true" />
                {{ viewOf(id)!.delta! > 0 ? '+' : '' }}{{ viewOf(id)!.delta }} %
              </span>
              <span v-if="sub(id)" class="muted">{{ sub(id) }}</span>
            </span>
            <Sparkline v-if="(viewOf(id)?.points.length ?? 0) > 1" class="sp" :points="viewOf(id)!.points.map((p) => p[1] ?? 0)" :width="120" :height="26" :label="t('util.trend', { label: t(`util.metric.${id}`) })" />
          </button>
        </li>
      </ul>

      <Card v-if="selView" class="big">
        <div class="bighead">
          <div>
            <div class="bignum mono" aria-live="off">{{ shownValue }}</div>
            <div class="muted small">{{ t(`util.metric.${active}`) }} · {{ when }}</div>
          </div>
          <div v-if="stats" class="stats small muted">
            <span>{{ t('util.min') }} <b class="mono">{{ formatMetric(stats.min, selView.unit, locale) }}</b></span>
            <span>{{ t('util.avg') }} <b class="mono">{{ formatMetric(stats.avg, selView.unit, locale) }}</b></span>
            <span>{{ t('util.max') }} <b class="mono">{{ formatMetric(stats.max, selView.unit, locale) }}</b></span>
          </div>
        </div>
        <ResourceChart
          :points="selView.points" :unit="selView.unit" :label="t(`util.metric.${active}`)" :range="range" :height="height" :tone="tone(active)"
          :limit="selView.unit === 'percent' ? 100 : null" :warn-at-pct="selView.unit === 'percent' ? warnAt : undefined" :critical-at-pct="selView.unit === 'percent' ? criticalAt : undefined"
          @scrub="scrub = $event"
        />
      </Card>
      <p v-else class="muted"><Gauge :size="16" aria-hidden="true" /> {{ t('util.no_data') }}</p>
    </template>
  </section>
</template>

<style scoped>
.up { display: grid; gap: var(--sp-3); min-width: 0; }
.top { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); flex-wrap: wrap; }
.top h2 { margin: 0; }
.right { display: flex; align-items: center; gap: var(--sp-3); margin-left: auto; }
.mode { display: inline-flex; align-items: center; gap: var(--sp-2); color: var(--text-2); font-family: var(--mono-accent); }
.pulse { width: 8px; height: 8px; border-radius: 50%; background: var(--ok); animation: pl 2s ease-in-out infinite; }
@keyframes pl { 50% { opacity: 0.35; } }
@media (prefers-reduced-motion: reduce) { .pulse { animation: none; } }
.seg { display: inline-flex; padding: 2px; border-radius: 999px; background: var(--surface-2); border: 1px solid var(--border); }
.r { min-height: 2rem; padding: 0 0.8rem; border: 0; border-radius: 999px; background: transparent; color: var(--text-2); font: inherit; font-size: var(--fs-s); font-weight: 600; cursor: pointer; }
.r[aria-pressed="true"] { background: var(--surface); color: var(--text); box-shadow: var(--shadow-1); }
.r:focus-visible { outline: 2px solid var(--focus); }
.cards { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); }
.card { all: unset; box-sizing: border-box; display: grid; gap: 2px; width: 100%; height: 100%; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); cursor: pointer; box-shadow: var(--hl), var(--shadow-1); position: relative; --series-1: var(--accent); }
.card:hover { border-color: var(--border-strong, var(--accent)); }
.card:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.card.on { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); }
.lab { display: inline-flex; gap: 0.35rem; align-items: center; color: var(--text-2); font-size: var(--fs-s); }
.num { font-size: 1.6rem; font-weight: 650; letter-spacing: -0.02em; font-variant-numeric: tabular-nums; }
.meta { display: flex; gap: var(--sp-2); flex-wrap: wrap; min-height: 1.2rem; }
.delta { display: inline-flex; align-items: center; gap: 2px; font-weight: 650; color: var(--text-2); }
.sp { margin-top: var(--sp-1); --series-1: var(--accent); }
.lv-warning { --series-1: var(--warn); } .lv-warning .num { color: var(--warn); }
.lv-critical { --series-1: var(--danger); } .lv-critical .num { color: var(--danger); }
.lv-warning .sp { --series-1: var(--warn); } .lv-critical .sp { --series-1: var(--danger); }
.bighead { display: flex; justify-content: space-between; gap: var(--sp-4); flex-wrap: wrap; margin-bottom: var(--sp-3); }
.bignum { font-size: 2.25rem; font-weight: 650; letter-spacing: -0.03em; line-height: 1.1; font-variant-numeric: tabular-nums; }
.stats { display: flex; gap: var(--sp-4); align-items: flex-end; }
.stats b { color: var(--text); font-weight: 650; }
</style>
