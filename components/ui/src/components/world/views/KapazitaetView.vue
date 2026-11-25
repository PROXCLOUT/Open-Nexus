<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CircleAlert, CircleCheck, TriangleAlert } from 'lucide-vue-next'
import { useWorld } from '@/composables/useWorld'
import { levelOf, useLiveMetrics, type MetricId } from '@/composables/useLiveMetrics'
import Sparkline from '@/components/ui/Sparkline.vue'
import DataState from '../DataState.vue'
import { rng } from '../data/demo'
import type { S } from '@/api/types'

type Res = S['NodeCapacityResource']
/**
 * Per node and resource: one bar on the scale total x overcommit = [system | allocated | free] plus a used marker.
 * Status is always text + icon. Live utilisation: `GET /metrics/live` (SSE) with polling fallback (useLiveMetrics);
 * with demo capacity a synthetic random walk stands in.
 */
const w = useWorld()
const { t, locale } = useI18n()
const live = useLiveMetrics()

const demoSeries = ref(new Map<string, Record<MetricId, number[]>>())
let timer: ReturnType<typeof setInterval> | undefined
const r = rng(5)
function stepDemo() {
  if (w.capacity.source.value !== 'demo') return // synthetic series only exist in the development demo; real values come from the live metrics
  const m = new Map(demoSeries.value)
  for (const c of w.capacity.data.value ?? []) {
    const cur = m.get(c.nodeId) ?? { cpu: [], memory: [], disk: [] }
    const base = { cpu: 45, memory: 60, disk: 48 }
    for (const k of ['cpu', 'memory', 'disk'] as MetricId[]) {
      const prev = cur[k].at(-1) ?? base[k] + (c.nodeId.length % 5) * 4
      cur[k] = [...cur[k], Math.max(3, Math.min(98, prev + (r() - 0.5) * (k === 'disk' ? 1 : 9)))].slice(-40)
    }
    m.set(c.nodeId, cur)
  }
  demoSeries.value = m
}
onMounted(() => { for (let i = 0; i < 30; i++) stepDemo(); timer = setInterval(() => { if (document.visibilityState !== 'hidden') stepDemo() }, 2000) })
onBeforeUnmount(() => clearInterval(timer))
watch(() => w.capacity.data.value, stepDemo)

function liveOf(nodeId: string): { now: Record<MetricId, number | null>; history: Record<MetricId, number[]> } | null {
  if (w.capacity.source.value === 'demo') {
    const d = demoSeries.value.get(nodeId)
    return d ? { now: { cpu: d.cpu.at(-1) ?? null, memory: d.memory.at(-1) ?? null, disk: d.disk.at(-1) ?? null }, history: d } : null
  }
  return live.nodes.value.find((n) => n.id === nodeId) ?? null
}
const nf = (n: number, d = 1) => new Intl.NumberFormat(locale.value, { maximumFractionDigits: d }).format(n)
function fmt(v: number, unit: Res['unit']): string {
  if (unit === 'MB') return `${nf(v / 1024)} GB`
  return unit === 'cores' ? `${nf(v)} ${t('cc.cap.cores')}` : `${nf(v, 0)} GB`
}
function seg(res: Res) {
  const scale = res.total * res.overcommitRatio
  const sys = (res.systemReserved / scale) * 100
  const alloc = (Math.min(res.allocated, res.allocatable) / scale) * 100
  const free = Math.max(0, 100 - sys - alloc)
  const used = res.used == null ? null : Math.min(100, (res.used / scale) * 100)
  const pct = res.allocatable > 0 ? Math.round((res.allocated / res.allocatable) * 100) : 0
  return { sys, alloc, free, used, pct, over: res.allocated > res.allocatable ? ((res.allocated - res.allocatable) / scale) * 100 : 0 }
}
const rows = computed(() => w.capacity.data.value ?? [])
const selId = computed(() => w.selectedServer.value)
const icon = (s: string) => (s === 'critical' ? CircleAlert : s === 'warning' ? TriangleAlert : CircleCheck)
</script>

<template>
  <div class="cc-page">
    <DataState :source="w.capacity.source.value" :empty="w.capacity.source.value !== 'loading' && !rows.length" @retry="w.capacity.reload()">
      <div class="legend" role="note">
        <span><i class="sw sys" />{{ t('cc.cap.system') }}</span><span><i class="sw alloc" />{{ t('cc.cap.allocated') }}</span><span><i class="sw free" />{{ t('cc.cap.free') }}</span><span><i class="sw mark" />{{ t('cc.cap.used') }}</span>
      </div>
      <div class="cc-grid">
        <section v-for="n in rows" :key="n.nodeId" class="cc-panel node" :class="{ sel: selId === `server:${n.nodeId}` }" :aria-label="n.name">
          <h2><button type="button" class="cc-link" @click="w.select({ type: 'server', id: `server:${n.nodeId}` })">{{ n.name }}</button></h2>
          <div v-for="res in n.capacity.resources" :key="res.resource" class="res">
            <div class="rh">
              <span>{{ t(`cc.cap.res.${res.resource}`) }}</span>
              <span class="cc-status" :class="res.status"><component :is="icon(res.status)" :size="13" aria-hidden="true" />{{ seg(res).pct }} % · {{ t(`cc.cap.status.${res.status}`) }}</span>
            </div>
            <div class="bar" role="meter" :aria-label="`${n.name} ${t(`cc.cap.res.${res.resource}`)}`" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="seg(res).pct" :aria-valuetext="`${seg(res).pct} %`">
              <i class="sys" :style="{ width: `${seg(res).sys}%` }" />
              <i class="alloc" :class="res.status" :style="{ width: `${seg(res).alloc}%` }" />
              <i class="free" :style="{ width: `${seg(res).free}%` }" />
              <b v-if="seg(res).used !== null" class="mark" :style="{ left: `${seg(res).used}%` }" />
            </div>
            <div class="nums cc-mono">
              <span>{{ t('cc.cap.allocated') }} {{ fmt(res.allocated, res.unit) }}</span>
              <span>{{ t('cc.cap.free') }} {{ fmt(Math.max(0, res.allocatable - res.allocated), res.unit) }}</span>
              <span v-if="res.used != null">{{ t('cc.cap.used') }} {{ fmt(res.used, res.unit) }}</span>
              <span class="cc-muted">{{ t('cc.cap.total') }} {{ fmt(res.total, res.unit) }}<template v-if="res.overcommitRatio > 1"> × {{ res.overcommitRatio }}</template></span>
            </div>
          </div>
          <div v-if="liveOf(n.nodeId)" class="livebox" :aria-label="t('cc.cap.live')">
            <h3>{{ t('cc.cap.live') }} <span v-if="w.capacity.source.value !== 'demo'" class="cc-muted">· {{ live.source.value === 'sse' ? t('cc.cap.live_sse') : t('cc.cap.live_poll') }}</span></h3>
            <div class="spk">
              <div v-for="m in (['cpu', 'memory', 'disk'] as MetricId[])" :key="m" class="s">
                <span class="cc-muted">{{ t(`cc.cap.live.${m}`) }}</span>
                <span class="cc-mono v" :class="levelOf(liveOf(n.nodeId)!.now[m])">{{ liveOf(n.nodeId)!.now[m] == null ? '–' : `${Math.round(liveOf(n.nodeId)!.now[m]!)} %` }}</span>
                <Sparkline v-if="liveOf(n.nodeId)!.history[m].length > 1" :points="liveOf(n.nodeId)!.history[m]" :label="`${t(`cc.cap.live.${m}`)}: ${Math.round(liveOf(n.nodeId)!.now[m] ?? 0)} %`" :width="88" :height="24" />
              </div>
            </div>
          </div>
        </section>
      </div>
    </DataState>
  </div>
</template>

<style scoped>
.legend { display: flex; flex-wrap: wrap; gap: var(--sp-3) var(--sp-4); font-size: var(--fs-xs); color: var(--text-2); margin-bottom: var(--sp-3); }
.legend span { display: inline-flex; align-items: center; gap: 6px; }
.sw { width: 16px; height: 8px; border-radius: 2px; display: inline-block; }
.sw.mark { width: 3px; height: 14px; background: var(--text); }
.sys { background: repeating-linear-gradient(45deg, var(--surface-3), var(--surface-3) 3px, var(--border-strong) 3px, var(--border-strong) 4px); }
.alloc { background: var(--series-1); }
.free { background: var(--viz-track); }
.node.sel { border-color: var(--accent); box-shadow: var(--glow); }
.node h2 { text-transform: none; letter-spacing: 0; font-size: var(--fs); }
.res { margin-bottom: var(--sp-3); }
.rh { display: flex; justify-content: space-between; gap: var(--sp-2); font-size: var(--fs-s); margin-bottom: 6px; }
.bar { position: relative; display: flex; height: 14px; border-radius: 4px; overflow: hidden; background: var(--viz-track); gap: 2px; }
.bar i { display: block; height: 100%; }
.bar i.alloc.warning { background: var(--viz-warn); } .bar i.alloc.critical { background: var(--viz-danger); }
.bar .mark { position: absolute; top: -2px; bottom: -2px; width: 3px; margin-left: -1.5px; background: var(--text); border-radius: 2px; box-shadow: 0 0 0 2px var(--surface); }
.nums { display: flex; flex-wrap: wrap; gap: 2px var(--sp-3); margin-top: 6px; font-size: var(--fs-xs); }
.livebox { border-top: 1px solid var(--border); padding-top: var(--sp-2); }
.livebox h3 { margin: 0 0 var(--sp-2); font-size: var(--fs-xs); letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-2); font-weight: 600; }
.spk { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--sp-2); }
.s { display: grid; gap: 2px; font-size: var(--fs-xs); }
.v { font-size: var(--fs); font-weight: 650; }
.v.warning { color: var(--warn); } .v.critical { color: var(--danger); }
</style>
