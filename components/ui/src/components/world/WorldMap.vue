<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Maximize2, ZoomIn, ZoomOut } from 'lucide-vue-next'
import { useWorld } from '@/composables/useWorld'
import { MAP_H, MAP_W, project } from './geo/projection'
import { countryShapes } from './geo/topo'
import { centroid, countryName, numericOf } from './geo/countries'
import { bubbleRadius } from './data/flows'
import { HOME, bezier, curve, geoLines, serverPositions, type GeoLine } from './data/geoLines'
import { KIND_COLOR, KIND_DASH, topoIdOf, type Kind, type LiveEvent } from './data/model'

/** Strategic map: Equal Earth projection, origin bubbles (volume), flow lines + particles to our servers, anomaly pulses. */
const props = defineProps<{ panelOpen?: boolean }>()
const w = useWorld()
const { t, locale } = useI18n()

interface View { x: number; y: number; k: number }
const root = ref<HTMLElement>()
const size = ref({ w: 800, h: 500 })
const view = ref<View>({ x: 0, y: 0, k: 1 })
const hover = ref<{ id: string; sx: number; sy: number } | null>(null)
const reduced = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches
const K_MAX = 14
const shapes = countryShapes()

// ---- projection of data ----
const serverIds = computed(() => w.servers.value.map((s) => s.id))
const serverPos = computed(() => serverPositions(serverIds.value.length ? serverIds.value : ['__home']))
const maxVolume = computed(() => w.origins.value[0]?.volume ?? 1)
const shown = computed(() => w.origins.value.slice(0, 300))
const bubbles = computed(() => shown.value.map((o) => {
  const [x, y] = project(o.lon, o.lat)
  const dom = (Object.entries(o.byKind) as [Kind, number][]).sort((a, b) => b[1] - a[1])[0]
  const kind: Kind | null = dom && dom[1] > 0 ? dom[0] : null
  return { o, x, y, r: bubbleRadius(o.volume, maxVolume.value, 3.2, 17), kind }
}))
const originMap = computed(() => new Map(w.origins.value.map((o) => [o.id, o])))
const gLines = computed<GeoLine[]>(() => geoLines(w.lines.value, originMap.value, w.serverOf, serverPos.value))
const servers = computed(() => w.servers.value.map((s) => ({ s, pos: serverPos.value.get(s.id) ?? project(HOME.lon, HOME.lat) })))
const anomalyMarks = computed(() => (w.anomalies.data.value ?? []).map((a) => {
  let pos: [number, number] | undefined
  if (a.target.type === 'origin') { const o = originMap.value.get(a.target.id); if (o) pos = project(o.lon, o.lat) }
  else { const tid = topoIdOf(a.target.type, a.target.id); pos = serverPos.value.get(w.serverOf(tid) ?? '') }
  return pos ? { a, x: pos[0], y: pos[1] } : null
}).filter((x): x is NonNullable<typeof x> => !!x))

const selectedOrigin = computed(() => w.selection.value?.type === 'origin' ? w.selection.value.id : null)
const selectedCountry = computed(() => numericOf(w.selectedOrigin.value?.country))
const hoverBubble = computed(() => (hover.value ? bubbles.value.find((b) => b.o.id === hover.value!.id) : undefined))
const lineActive = (l: GeoLine) => !selectedOrigin.value && !w.selectedServer.value ? true : l.originId === selectedOrigin.value || l.serverId === w.selectedServer.value

// ---- graticule (computed once) ----
const graticule = (() => {
  let d = ''
  for (let lon = -150; lon <= 180; lon += 30) { for (let lat = -80; lat <= 85; lat += 5) { const [x, y] = project(lon, lat); d += `${lat === -80 ? 'M' : 'L'}${x.toFixed(1)} ${y.toFixed(1)}` } }
  for (let lat = -60; lat <= 60; lat += 30) { for (let lon = -180; lon <= 180; lon += 5) { const [x, y] = project(lon, lat); d += `${lon === -180 ? 'M' : 'L'}${x.toFixed(1)} ${y.toFixed(1)}` } }
  return d
})()
const outline = (() => {
  let d = ''
  for (let lat = -90; lat <= 90; lat += 3) { const [x, y] = project(180, lat); d += `${lat === -90 ? 'M' : 'L'}${x.toFixed(1)} ${y.toFixed(1)}` }
  for (let lat = 90; lat >= -90; lat -= 3) { const [x, y] = project(-180, lat); d += `L${x.toFixed(1)} ${y.toFixed(1)}` }
  return `${d}Z`
})()

// ---- view: fit, tween, pan/zoom ----
const ease = (x: number) => (x < 0.5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2)
let viewRaf = 0
function flyTo(to: View, ms = 500) {
  cancelAnimationFrame(viewRaf)
  if (reduced || ms === 0) { view.value = to; return }
  const from = { ...view.value }
  const t0 = performance.now()
  const step = (now: number) => {
    const p = ease(Math.min(1, (now - t0) / ms))
    const k = from.k * Math.pow(to.k / from.k, p)
    view.value = { k, x: from.x + (to.x - from.x) * p, y: from.y + (to.y - from.y) * p }
    if (now - t0 < ms) viewRaf = requestAnimationFrame(step)
  }
  viewRaf = requestAnimationFrame(step)
}
const minK = computed(() => Math.min(size.value.w / MAP_W, size.value.h / MAP_H) * 0.9)
function fitView(): View {
  const { w: W, h: H } = size.value
  if (H > W * 1.1) {
    // portrait: larger map around Europe/Atlantic; pan for the rest
    const k = Math.max(minK.value, (H * 0.62) / MAP_H)
    const [cx, cy] = project(10, 35)
    return { k, x: W / 2 - cx * k, y: H * 0.42 - cy * k }
  }
  // desktop: keep the map clear of the left HUD column (19rem + gutters)
  const left = W >= 1000 ? 336 : 0
  const k = Math.min((W - left) / MAP_W, (H - 8) / MAP_H) * 1.02
  return { k, x: left + (W - left - MAP_W * k) / 2, y: (H - MAP_H * k) / 2 }
}
function centerOn(x: number, y: number, k: number): View {
  const wide = size.value.w > 760 && props.panelOpen
  return { k, x: (size.value.w - (wide ? 360 : 0)) / 2 - x * k, y: size.value.h / 2 - y * k }
}
function zoomAt(cx: number, cy: number, k: number) {
  const nk = Math.min(K_MAX, Math.max(minK.value, k))
  const v = view.value
  view.value = { k: nk, x: cx - ((cx - v.x) / v.k) * nk, y: cy - ((cy - v.y) / v.k) * nk }
}
function zoomBy(f: number) {
  cancelAnimationFrame(viewRaf)
  const v = view.value
  const nk = Math.min(K_MAX, Math.max(minK.value, v.k * f))
  const cx = size.value.w / 2, cy = size.value.h / 2
  flyTo({ k: nk, x: cx - ((cx - v.x) / v.k) * nk, y: cy - ((cy - v.y) / v.k) * nk }, 220)
}
function fit() { flyTo(fitView(), 450) }
function panBy(dx: number, dy: number) { cancelAnimationFrame(viewRaf); view.value = { ...view.value, x: view.value.x + dx, y: view.value.y + dy } }

// pointer
const pointers = new Map<number, { x: number; y: number }>()
let pan: { x: number; y: number; vx: number; vy: number } | null = null
let pinch: { d: number; k: number } | null = null
let moved = false
const panning = ref(false)
const local = (e: { clientX: number; clientY: number }) => { const r = root.value!.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top } }
function onDown(e: PointerEvent) {
  cancelAnimationFrame(viewRaf)
  pointers.set(e.pointerId, local(e))
  if (pointers.size === 1) { pan = { ...local(e), vx: view.value.x, vy: view.value.y }; moved = false }
  if (pointers.size === 2) { const [a, b] = [...pointers.values()] as [{ x: number; y: number }, { x: number; y: number }]; pinch = { d: Math.hypot(a.x - b.x, a.y - b.y) || 1, k: view.value.k }; moved = true }
}
function onMove(e: PointerEvent) {
  if (pointers.has(e.pointerId)) pointers.set(e.pointerId, local(e))
  if (pointers.size === 2 && pinch) {
    const [a, b] = [...pointers.values()] as [{ x: number; y: number }, { x: number; y: number }]
    zoomAt((a.x + b.x) / 2, (a.y + b.y) / 2, pinch.k * (Math.hypot(a.x - b.x, a.y - b.y) / pinch.d)); hover.value = null
  } else if (pointers.size === 1 && pan) {
    const p = local(e)
    const dx = p.x - pan.x, dy = p.y - pan.y
    if (!moved && Math.hypot(dx, dy) > 4) { moved = true; panning.value = true }
    if (moved) { view.value = { ...view.value, x: pan.vx + dx, y: pan.vy + dy }; hover.value = null }
  }
}
function onUp(e: PointerEvent) { pointers.delete(e.pointerId); if (pointers.size < 2) pinch = null; if (!pointers.size) { pan = null; panning.value = false } }
function onWheel(e: WheelEvent) { cancelAnimationFrame(viewRaf); const p = local(e); zoomAt(p.x, p.y, view.value.k * Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.0016))) }
function onBackground() { if (!moved && w.selection.value) w.clearSelection() }
function onKey(e: KeyboardEvent) {
  const step = 70
  const map: Record<string, () => void> = {
    ArrowLeft: () => panBy(step, 0), ArrowRight: () => panBy(-step, 0), ArrowUp: () => panBy(0, step), ArrowDown: () => panBy(0, -step),
    '+': () => zoomBy(1.4), '=': () => zoomBy(1.4), '-': () => zoomBy(1 / 1.4), _: () => zoomBy(1 / 1.4), '0': fit,
  }
  const f = map[e.key]
  if (f && !e.ctrlKey && !e.metaKey) { e.preventDefault(); f() }
}
function pickBubble(id: string) { if (!moved) w.select({ type: 'origin', id }) }
function pickServer(id: string) { if (!moved) w.select({ type: 'server', id }) }
function showHover(e: PointerEvent, id: string) { if (e.pointerType === 'mouse' && !pointers.size) { const p = local(e); hover.value = { id, sx: p.x, sy: p.y } } }

// follow the selection
watch(() => w.selection.value, (s) => {
  if (!s) return
  if (s.type === 'origin') { const b = bubbles.value.find((x) => x.o.id === s.id); if (b) flyTo(centerOn(b.x, b.y, Math.max(view.value.k, fitView().k * 1.8))) }
  else if (s.type === 'server' || s.type === 'target') { const sv = w.serverOf(s.id) ?? s.id; const p = serverPos.value.get(sv); if (p) flyTo(centerOn(p[0], p[1], Math.max(view.value.k, fitView().k * 4))) }
})

// ---- particles: one rAF loop drawing on a canvas overlay (never through Vue, never invalidating the SVG) ----
interface Particle { g: GeoLine; t: number; speed: number; ping: boolean }
let particles: Particle[] = []
let raf = 0
let last = 0
const canvas = ref<HTMLCanvasElement>()
const frameMs = shallowRef(0)
let frames = 0, acc = 0
const MAX_PARTICLES = 260
function rebuild() {
  particles = []
  if (reduced) return
  const max = gLines.value[0]?.count ?? 1
  for (const g of gLines.value) {
    const n = 1 + (g.count > max * 0.35 ? 2 : g.count > max * 0.1 ? 1 : 0)
    for (let i = 0; i < n && particles.length < MAX_PARTICLES; i++) particles.push({ g, t: (i / n + (g.count % 7) / 7) % 1, speed: 0.09 + 0.2 * Math.sqrt(g.count / max), ping: false })
  }
}
function ping(ev: LiveEvent) {
  const c = centroid(ev.origin?.country)
  if (reduced || !c || !ev.target) return
  const k = (ev.type.startsWith('waf') ? 'waf' : ev.type.startsWith('ips') ? 'ips' : ev.type.startsWith('login') ? 'login' : 'malware') as Kind
  const sid = w.serverOf(topoIdOf(ev.target.type, ev.target.id)) ?? serverIds.value[0]
  const to = sid ? serverPos.value.get(sid) : serverPos.value.values().next().value
  if (!to) return
  const [x1, y1] = project(c.lon, c.lat)
  const dist = Math.hypot(to[0] - x1, to[1] - y1)
  particles.push({ g: { key: 'ping', originId: '', serverId: sid ?? '', kind: k, count: 1, x1, y1, x2: to[0], y2: to[1], cx: (x1 + to[0]) / 2, cy: (y1 + to[1]) / 2 - dist * 0.22 }, t: 0, speed: 0.55, ping: true })
}
function sizeCanvas() {
  const c = canvas.value
  if (!c) return
  const dpr = Math.min(2, window.devicePixelRatio || 1)
  c.width = Math.round(size.value.w * dpr)
  c.height = Math.round(size.value.h * dpr)
}
function frame(now: number) {
  const dt = Math.min(0.1, (now - (last || now)) / 1000)
  if (last) { acc += now - last; frames++; if (frames === 60) { frameMs.value = acc / 60; frames = 0; acc = 0 } }
  last = now
  const c = canvas.value
  const ctx = c?.getContext('2d')
  if (c && ctx) {
    const dpr = c.width / Math.max(1, size.value.w)
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
    ctx.clearRect(0, 0, size.value.w, size.value.h)
    const v = view.value
    const sel = selectedOrigin.value, ssv = w.selectedServer.value
    const focus = !!(sel || ssv)
    for (let i = particles.length - 1; i >= 0; i--) {
      const q = particles[i]!
      q.t += q.speed * dt
      if (q.ping && q.t >= 1) { particles.splice(i, 1); continue }
      q.t %= 1
      const [x, y] = bezier(q.g, q.t)
      const hit = focus && (q.g.originId === sel || q.g.serverId === ssv)
      ctx.globalAlpha = focus && !q.ping && !hit ? 0.07 : q.ping ? 1 : Math.sin(Math.PI * q.t) * 0.9
      ctx.fillStyle = q.ping ? '#ffffff' : KIND_COLOR[q.g.kind]
      ctx.beginPath()
      ctx.arc(x * v.k + v.x, y * v.k + v.y, q.ping ? 3.2 : hit ? 2.8 : 2.1, 0, 6.2832)
      ctx.fill()
    }
  }
  raf = requestAnimationFrame(frame)
}
function onVisibility() { cancelAnimationFrame(raf); last = 0; if (!document.hidden && !reduced) raf = requestAnimationFrame(frame) }
watch(gLines, () => { void Promise.resolve().then(rebuild) })

let ro: ResizeObserver | undefined
let first = true
let offPing: (() => void) | undefined
onMounted(() => {
  ro = new ResizeObserver(() => {
    const r = root.value!.getBoundingClientRect()
    size.value = { w: r.width, h: r.height }
    sizeCanvas()
    if (first && r.width > 0) { first = false; view.value = fitView() }
  })
  ro.observe(root.value!)
  rebuild()
  document.addEventListener('visibilitychange', onVisibility)
  onVisibility()
  offPing = w.feed.onEvent(ping)
})
onBeforeUnmount(() => { ro?.disconnect(); cancelAnimationFrame(viewRaf); cancelAnimationFrame(raf); document.removeEventListener('visibilitychange', onVisibility); offPing?.() })
defineExpose({ fit, zoomBy, frameMs })

const groupTransform = computed(() => `translate(${view.value.x.toFixed(2)} ${view.value.y.toFixed(2)}) scale(${view.value.k.toFixed(4)})`)
const tipStyle = computed(() => {
  const h = hover.value
  if (!h) return {}
  const flip = h.sx > size.value.w - 240
  return { left: `${flip ? h.sx - 230 : h.sx + 14}px`, top: `${Math.max(8, Math.min(h.sy + 12, size.value.h - 120))}px` }
})
const nf = (n: number) => new Intl.NumberFormat(locale.value).format(n)
</script>

<template>
  <div ref="root" class="map" :class="{ panning }" tabindex="0" role="group" :aria-label="t('cc.map.aria')" :aria-describedby="'map-keys'" @keydown="onKey">
    <p id="map-keys" class="sr">{{ t('cc.map.keys') }}</p>
    <svg
      class="svg" :style="{ '--ik': (1 / view.k).toFixed(4) }" aria-hidden="true"
      @pointerdown="onDown" @pointermove="onMove" @pointerup="onUp" @pointercancel="onUp" @wheel.prevent="onWheel" @click="onBackground"
    >
      <g :transform="groupTransform">
        <path :d="outline" class="sea" />
        <path :d="graticule" class="grat" />
        <g class="land">
          <path v-for="c in shapes" :key="c.id" :d="c.d" :class="{ hi: selectedCountry === c.id }" />
        </g>
        <g class="lines">
          <path v-for="g in gLines" :key="g.key" :d="curve(g)" class="ln" :class="{ dim: !lineActive(g) }" :stroke="KIND_COLOR[g.kind]" :stroke-dasharray="KIND_DASH[g.kind]" />
        </g>
        <g class="bubbles">
          <g v-for="b in bubbles" :key="b.o.id" :transform="`translate(${b.x.toFixed(1)} ${b.y.toFixed(1)})`" class="ob" :class="{ sel: selectedOrigin === b.o.id }" @click.stop="pickBubble(b.o.id)" @pointerenter="showHover($event, b.o.id)" @pointermove="showHover($event, b.o.id)" @pointerleave="hover = null">
            <circle class="hit" :r="Math.max(b.r, 8)" />
            <circle class="dot" :r="b.r" :fill="b.kind ? KIND_COLOR[b.kind] : '#8f9cb2'" :stroke="b.kind ? KIND_COLOR[b.kind] : '#8f9cb2'" />
          </g>
        </g>
        <g class="servers">
          <g v-for="s in servers" :key="s.s.id" :transform="`translate(${s.pos[0].toFixed(1)} ${s.pos[1].toFixed(1)})`" class="sv" :class="{ sel: w.selectedServer.value === s.s.id, crit: s.s.status === 'critical', warn: s.s.status === 'warning' }" @click.stop="pickServer(s.s.id)">
            <circle class="hit" r="12" />
            <path class="hex" d="M0 -7L6.1 -3.5V3.5L0 7L-6.1 3.5V-3.5Z" />
            <text v-if="view.k > minK * 2.6 || w.selectedServer.value === s.s.id" class="lbl" y="19">{{ s.s.label }}</text>
          </g>
        </g>
        <g class="anoms">
          <g v-for="m in anomalyMarks" :key="m.a.id" :transform="`translate(${m.x.toFixed(1)} ${m.y.toFixed(1)})`" class="an" :class="`sv-${m.a.severity}`" @click.stop="w.focusTarget(m.a.target.type, m.a.target.id) || w.focusRef(m.a.target.id)">
            <circle class="pulse" r="9" />
            <circle class="pulse p2" r="9" />
            <path class="tri" d="M0 -8L8 6H-8Z" />
            <path class="bang" d="M0 -3V1M0 3.4V3.6" />
          </g>
        </g>
      </g>
    </svg>
    <canvas ref="canvas" class="particles" aria-hidden="true" />

    <div v-if="hoverBubble" class="tip" :style="tipStyle" role="status">
      <strong>{{ countryName(hoverBubble.o.country, locale) }}</strong>
      <span v-if="hoverBubble.o.asn" class="mono"> {{ `AS${hoverBubble.o.asn}` }}</span>
      <div class="muted">{{ hoverBubble.o.asnName }}</div>
      <dl>
        <dt>{{ t('cc.origin.volume') }}</dt><dd class="mono">{{ nf(hoverBubble.o.volume) }}</dd>
        <dt>{{ t('cc.origin.blocked') }}</dt><dd class="mono">{{ nf(hoverBubble.o.blocked) }}</dd>
        <dt v-if="hoverBubble.kind">{{ t('cc.origin.main_kind') }}</dt><dd v-if="hoverBubble.kind">{{ t(`cc.kind.${hoverBubble.kind}`) }}</dd>
      </dl>
    </div>

    <div class="zoom" role="group" :aria-label="t('world.zoom.group')">
      <button type="button" :aria-label="t('world.zoom.in')" :title="t('world.zoom.in')" @click="zoomBy(1.4)"><ZoomIn :size="18" aria-hidden="true" /></button>
      <button type="button" :aria-label="t('world.zoom.out')" :title="t('world.zoom.out')" @click="zoomBy(1 / 1.4)"><ZoomOut :size="18" aria-hidden="true" /></button>
      <button type="button" :aria-label="t('world.zoom.fit')" :title="t('world.zoom.fit')" @click="fit()"><Maximize2 :size="16" aria-hidden="true" /></button>
    </div>
  </div>
</template>

<style scoped>
.map { position: absolute; inset: 0; overflow: hidden; outline: none; cursor: grab; touch-action: none; }
.map.panning { cursor: grabbing; }
.map:focus-visible { box-shadow: inset 0 0 0 2px var(--focus); }
.svg { width: 100%; height: 100%; display: block; }
.particles { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
.sea { fill: rgb(76 211 255 / 0.025); stroke: rgb(76 211 255 / 0.35); stroke-width: 1; vector-effect: non-scaling-stroke; }
.grat { fill: none; stroke: rgb(76 211 255 / 0.1); stroke-width: calc(1px * var(--ik)); }
.land path { fill: #142238; stroke: rgb(120 170 220 / 0.38); stroke-width: calc(0.7px * var(--ik)); }
.land path.hi { fill: #1d3a5c; stroke: var(--accent); }
.ln { fill: none; stroke-width: 1.3; opacity: 0.5; vector-effect: non-scaling-stroke; transition: opacity var(--dur); }
.ln.dim { opacity: 0.06; }
.ob { cursor: pointer; }
.ob .hit { fill: transparent; transform: scale(var(--ik)); transform-box: fill-box; transform-origin: center; }
.ob .dot { fill-opacity: 0.32; stroke-width: 1.3; vector-effect: non-scaling-stroke; transform: scale(var(--ik)); transform-box: fill-box; transform-origin: center; transition: fill-opacity var(--dur); }
.ob:hover .dot, .ob.sel .dot { fill-opacity: 0.6; }
.ob.sel .dot { stroke: #fff; stroke-width: 2.2; }
.sv { cursor: pointer; }
.sv .hit { fill: transparent; }
.sv .hex { fill: var(--surface); stroke: var(--accent); stroke-width: 1.6; vector-effect: non-scaling-stroke; transform: scale(var(--ik)); transform-box: fill-box; transform-origin: center; filter: drop-shadow(0 0 4px rgb(76 211 255 / 0.7)); }
.sv.warn .hex { stroke: var(--warn); } .sv.crit .hex { stroke: var(--danger); stroke-dasharray: 3 2; }
.sv.sel .hex { fill: var(--accent); }
.sv .lbl { font: 600 10px var(--mono); fill: var(--text); text-anchor: middle; paint-order: stroke; stroke: var(--bg); stroke-width: 3px; transform: scale(var(--ik)); transform-box: fill-box; transform-origin: center top; }
.an { cursor: pointer; --c: var(--warn); }
.an.sv-critical { --c: var(--danger); } .an.sv-info { --c: var(--accent); }
.an .tri { fill: var(--bg); stroke: var(--c); stroke-width: 1.8; vector-effect: non-scaling-stroke; stroke-linejoin: round; transform: scale(var(--ik)); transform-box: fill-box; transform-origin: center; }
.an .bang { stroke: var(--c); stroke-width: 1.8; stroke-linecap: round; transform: scale(var(--ik)); transform-origin: 0 0; vector-effect: non-scaling-stroke; fill: none; }
.an .pulse { fill: none; stroke: var(--c); stroke-width: 1.5; vector-effect: non-scaling-stroke; opacity: 0; transform: scale(var(--ik)); transform-origin: 0 0; }
@media (prefers-reduced-motion: no-preference) {
  .an .pulse { animation: ring 2.4s ease-out infinite; }
  .an .pulse.p2 { animation-delay: 1.2s; }
}
@keyframes ring { 0% { opacity: 0.9; transform: scale(calc(var(--ik) * 0.8)); } 100% { opacity: 0; transform: scale(calc(var(--ik) * 3.2)); } }
@media (prefers-reduced-motion: reduce) { .an .pulse { opacity: 0.5; transform: scale(calc(var(--ik) * 1.6)); } }
.tip { position: absolute; z-index: 4; min-width: 12rem; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: color-mix(in srgb, var(--surface) 90%, transparent); font-size: var(--fs-s); pointer-events: none; box-shadow: var(--shadow-2); }
.tip dl { display: grid; grid-template-columns: auto 1fr; gap: 2px var(--sp-3); margin: var(--sp-2) 0 0; }
.tip dt { color: var(--text-2); } .tip dd { margin: 0; text-align: right; }
.muted { color: var(--text-2); } .mono { font-family: var(--mono); font-variant-numeric: tabular-nums; }
.zoom { position: absolute; right: var(--sp-3); bottom: var(--sp-3); display: flex; flex-direction: column; border: 1px solid var(--border-strong); border-radius: var(--radius); background: color-mix(in srgb, var(--surface) 90%, transparent); overflow: hidden; z-index: 3; }
.zoom button { width: var(--touch); height: var(--touch); display: grid; place-items: center; border: 0; background: none; color: var(--text); cursor: pointer; }
.zoom button + button { border-top: 1px solid var(--border); }
.zoom button:hover { background: var(--accent-soft); color: var(--accent); }
.zoom button:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
</style>
