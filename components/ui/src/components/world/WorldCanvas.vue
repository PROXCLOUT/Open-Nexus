<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Maximize2, ZoomIn, ZoomOut } from 'lucide-vue-next'
import type { TopoEdge, TopoNode } from '@/composables/useTopology'
import { hash01, type Layout, type Placed } from './layout'
import { STATUS_GLYPH, metricRows, shapeOf } from './meta'
import WorldLegend from './WorldLegend.vue'

const props = defineProps<{ nodes: TopoNode[]; edges: TopoEdge[]; layout: Layout; focusId: string | null; panelOpen: boolean; badges?: Map<string, { waf: number; bans: number; cves: number; malware: number; certDays: number | null }> }>()
const emit = defineEmits<{ focus: [id: string | null] }>()
const { t } = useI18n()

interface View { x: number; y: number; k: number }
const root = ref<HTMLElement>()
const svg = ref<SVGSVGElement>()
const particleLayer = ref<SVGGElement>()
const size = ref({ w: 800, h: 600 })
const view = ref<View>({ x: 0, y: 0, k: 1 })
const pos = shallowRef<Map<string, Placed>>(new Map())
const hover = ref<{ id: string; sx: number; sy: number } | null>(null)
const reduced = typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches
const K_MIN = 0.08
const K_MAX = 4

const byId = computed(() => new Map(props.nodes.map((n) => [n.id, n])))
const related = computed(() => {
  const f = props.focusId
  if (!f) return null
  const s = new Set<string>([f])
  for (const e of props.edges) { if (e.from === f) s.add(e.to); else if (e.to === f) s.add(e.from) }
  return s
})
const hoverNode = computed(() => (hover.value ? byId.value.get(hover.value.id) : undefined))

// ---- animation helpers (single rAF tween at a time per concern) ----
const ease = (x: number) => (x < 0.5 ? 4 * x * x * x : 1 - Math.pow(-2 * x + 2, 3) / 2)
let viewRaf = 0
function flyTo(to: View, ms = 650) {
  cancelAnimationFrame(viewRaf)
  if (reduced || ms === 0) { view.value = to; return }
  const from = { ...view.value }
  const t0 = performance.now()
  const step = (now: number) => {
    const p = Math.min(1, (now - t0) / ms)
    const e = ease(p)
    // zoom interpolates in log space so the motion feels even
    const k = from.k * Math.pow(to.k / from.k, e)
    view.value = { k, x: from.x + (to.x - from.x) * e, y: from.y + (to.y - from.y) * e }
    if (p < 1) viewRaf = requestAnimationFrame(step)
  }
  viewRaf = requestAnimationFrame(step)
}

let posRaf = 0
watch(() => props.layout, (next) => {
  cancelAnimationFrame(posRaf)
  const from = pos.value
  if (!from.size || reduced) { pos.value = next.pos; return }
  const t0 = performance.now()
  const step = (now: number) => {
    const p = Math.min(1, (now - t0) / 700)
    const e = ease(p)
    const m = new Map<string, Placed>()
    for (const [id, to] of next.pos) {
      const f = from.get(id)
      m.set(id, f ? { x: f.x + (to.x - f.x) * e, y: f.y + (to.y - f.y) * e, r: to.r } : to)
    }
    pos.value = p < 1 ? m : next.pos
    if (p < 1) posRaf = requestAnimationFrame(step)
  }
  posRaf = requestAnimationFrame(step)
}, { immediate: true })

// ---- view fitting ----
function fitView(): View {
  const b = props.layout.bounds
  const pad = 40
  const bw = Math.max(1, b.maxX - b.minX) + pad * 2
  const bh = Math.max(1, b.maxY - b.minY) + pad * 2
  const k = Math.min(Math.max(Math.min(size.value.w / bw, (size.value.h - 56) / bh), K_MIN), 1.15)
  return { k, x: size.value.w / 2 - ((b.minX + b.maxX) / 2) * k, y: size.value.h / 2 + 20 - ((b.minY + b.maxY) / 2) * k }
}
function fit(animate = true) { flyTo(fitView(), animate ? 650 : 0) }

function viewOn(id: string): View | null {
  const p = props.layout.pos.get(id)
  if (!p) return null
  const k = Math.min(Math.max(view.value.k, 1.6), 2.2)
  const narrow = size.value.w < 760
  const cx = narrow ? size.value.w / 2 : (size.value.w - 360) / 2
  const cy = narrow ? size.value.h * 0.27 : size.value.h / 2
  return { k, x: cx - p.x * k, y: cy - p.y * k }
}

let prevView: View | null = null
watch(() => props.focusId, (id, old) => {
  if (id) {
    if (!old) prevView = { ...view.value }
    const v = viewOn(id)
    if (v) flyTo(v)
  } else if (old) {
    flyTo(prevView ?? fitView())
    prevView = null
  }
})

function zoomAt(cx: number, cy: number, k: number) {
  const nk = Math.min(K_MAX, Math.max(K_MIN, k))
  const v = view.value
  view.value = { k: nk, x: cx - ((cx - v.x) / v.k) * nk, y: cy - ((cy - v.y) / v.k) * nk }
}
function zoomBy(f: number) { cancelAnimationFrame(viewRaf); flyTo({ ...zoomTarget(f) }, 250) }
function zoomTarget(f: number): View {
  const v = view.value
  const nk = Math.min(K_MAX, Math.max(K_MIN, v.k * f))
  const cx = size.value.w / 2, cy = size.value.h / 2
  return { k: nk, x: cx - ((cx - v.x) / v.k) * nk, y: cy - ((cy - v.y) / v.k) * nk }
}

// ---- pointer: pan, pinch, wheel ----
const pointers = new Map<number, { x: number; y: number }>()
let pan: { x: number; y: number; vx: number; vy: number } | null = null
let pinch: { d: number; k: number } | null = null
let moved = false
const panning = ref(false)

function local(e: { clientX: number; clientY: number }) {
  const r = root.value!.getBoundingClientRect()
  return { x: e.clientX - r.left, y: e.clientY - r.top }
}
function onDown(e: PointerEvent) {
  cancelAnimationFrame(viewRaf)
  pointers.set(e.pointerId, local(e))
  if (pointers.size === 1) { pan = { ...local(e), vx: view.value.x, vy: view.value.y }; moved = false }
  if (pointers.size === 2) {
    const [a, b] = [...pointers.values()] as [{ x: number; y: number }, { x: number; y: number }]
    pinch = { d: Math.hypot(a.x - b.x, a.y - b.y) || 1, k: view.value.k }
    moved = true
  }
}
function onMove(e: PointerEvent) {
  if (pointers.has(e.pointerId)) pointers.set(e.pointerId, local(e))
  if (pointers.size === 2 && pinch) {
    const [a, b] = [...pointers.values()] as [{ x: number; y: number }, { x: number; y: number }]
    zoomAt((a.x + b.x) / 2, (a.y + b.y) / 2, pinch.k * (Math.hypot(a.x - b.x, a.y - b.y) / pinch.d))
    hover.value = null
  } else if (pointers.size === 1 && pan) {
    const p = local(e)
    const dx = p.x - pan.x, dy = p.y - pan.y
    if (!moved && Math.hypot(dx, dy) > 4) {
      moved = true; panning.value = true
      svg.value?.setPointerCapture(e.pointerId)
    }
    if (moved) { view.value = { ...view.value, x: pan.vx + dx, y: pan.vy + dy }; hover.value = null }
  }
}
function onUp(e: PointerEvent) {
  pointers.delete(e.pointerId)
  if (pointers.size < 2) pinch = null
  if (pointers.size === 0) { pan = null; panning.value = false }
}
function onBackgroundClick() { if (!moved && props.focusId) emit('focus', null) }
function onWheel(e: WheelEvent) {
  cancelAnimationFrame(viewRaf)
  const p = local(e)
  zoomAt(p.x, p.y, view.value.k * Math.exp(-e.deltaY * (e.ctrlKey ? 0.01 : 0.0016)))
}
function onNodeClick(id: string) { if (!moved) emit('focus', id) }
function onNodeKey(e: KeyboardEvent, id: string) {
  if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); emit('focus', id) }
}
function showHover(e: PointerEvent, id: string) {
  if (e.pointerType !== 'mouse' || pointers.size) return
  const p = local(e)
  hover.value = { id, sx: p.x, sy: p.y }
}
function showFocusHover(id: string) {
  const p = pos.value.get(id)
  if (!p) return
  hover.value = { id, sx: p.x * view.value.k + view.value.x, sy: p.y * view.value.k + view.value.y }
}

// ---- geometry ----
interface Geom { x1: number; y1: number; cx: number; cy: number; x2: number; y2: number }
function geom(e: TopoEdge, p: Map<string, Placed>): Geom | null {
  const a = p.get(e.from), b = p.get(e.to)
  if (!a || !b) return null
  const mx = (a.x + b.x) / 2, my = (a.y + b.y) / 2
  if (e.kind === 'contains') return { x1: a.x, y1: a.y, cx: mx, cy: my, x2: b.x, y2: b.y }
  const dx = b.x - a.x, dy = b.y - a.y
  const len = Math.hypot(dx, dy) || 1
  const off = len * 0.16 * (hash01(e.id) < 0.5 ? 1 : -1)
  return { x1: a.x, y1: a.y, cx: mx - (dy / len) * off, cy: my + (dx / len) * off, x2: b.x, y2: b.y }
}
const edgeD = (e: TopoEdge) => {
  const g = geom(e, pos.value)
  return g ? `M${g.x1.toFixed(1)} ${g.y1.toFixed(1)}Q${g.cx.toFixed(1)} ${g.cy.toFixed(1)} ${g.x2.toFixed(1)} ${g.y2.toFixed(1)}` : ''
}
const visibleEdges = computed(() => props.edges.filter((e) => pos.value.has(e.from) && pos.value.has(e.to)))
const edgeRelated = (e: TopoEdge) => !related.value || e.from === props.focusId || e.to === props.focusId

// ---- particles: one rAF loop updating a few circles directly (no Vue re-render) ----
interface Particle { el: SVGCircleElement; edge: TopoEdge; t: number; speed: number }
let particles: Particle[] = []
let partRaf = 0
let lastT = 0
const MAX_PARTICLES = 240
const SVGNS = 'http://www.w3.org/2000/svg'

function rebuildParticles() {
  const layer = particleLayer.value
  if (!layer) return
  layer.replaceChildren()
  particles = []
  if (reduced) return
  for (const e of props.edges) {
    if (!e.traffic || e.kind === 'contains' || particles.length >= MAX_PARTICLES) continue
    const n = 1 + Math.round(e.traffic * 2)
    for (let i = 0; i < n; i++) {
      const el = document.createElementNS(SVGNS, 'circle')
      el.setAttribute('r', '2.4')
      el.setAttribute('class', `pt s-${e.status}`)
      layer.appendChild(el)
      particles.push({ el, edge: e, t: (i + hash01(e.id)) / n % 1, speed: 0.07 + e.traffic * 0.22 })
    }
  }
}
function frame(now: number) {
  const dt = Math.min(0.1, (now - (lastT || now)) / 1000)
  lastT = now
  const p = pos.value
  const cache = new Map<string, Geom | null>()
  for (const q of particles) {
    q.t = (q.t + q.speed * dt) % 1
    let g = cache.get(q.edge.id)
    if (g === undefined) { g = geom(q.edge, p); cache.set(q.edge.id, g) }
    if (!g) { q.el.setAttribute('opacity', '0'); continue }
    const u = q.t, v = 1 - u
    q.el.setAttribute('cx', (v * v * g.x1 + 2 * v * u * g.cx + u * u * g.x2).toFixed(1))
    q.el.setAttribute('cy', (v * v * g.y1 + 2 * v * u * g.cy + u * u * g.y2).toFixed(1))
    q.el.setAttribute('opacity', !related.value || edgeRelated(q.edge) ? String(Math.sin(Math.PI * u) * 0.95) : '0')
  }
  partRaf = requestAnimationFrame(frame)
}
const edgeSig = computed(() => props.edges.map((e) => `${e.id}:${e.traffic ?? 0}:${e.status}`).join('|'))
watch(edgeSig, () => nextTick(rebuildParticles))

function onVisibility() {
  cancelAnimationFrame(partRaf)
  lastT = 0
  if (!document.hidden && !reduced) partRaf = requestAnimationFrame(frame)
}

// ---- lifecycle ----
let ro: ResizeObserver | undefined
let firstFit = true
onMounted(() => {
  ro = new ResizeObserver(() => {
    const r = root.value!.getBoundingClientRect()
    size.value = { w: r.width, h: r.height }
    if (firstFit && r.width > 0 && props.nodes.length) { firstFit = false; view.value = fitView() }
  })
  ro.observe(root.value!)
  rebuildParticles()
  document.addEventListener('visibilitychange', onVisibility)
  onVisibility()
})
watch(() => props.nodes.length, (n, o) => {
  if (firstFit && n && size.value.w > 0) { firstFit = false; view.value = fitView() }
  else if (!o && n) fit(false)
})
onBeforeUnmount(() => {
  ro?.disconnect()
  cancelAnimationFrame(viewRaf); cancelAnimationFrame(posRaf); cancelAnimationFrame(partRaf)
  document.removeEventListener('visibilitychange', onVisibility)
})
defineExpose({ fit, zoomBy })

// ---- labels (level of detail) ----
function showLabel(n: TopoNode): boolean {
  if (related.value?.has(n.id)) return true
  if (props.focusId) return view.value.k > 1.2
  if (n.type === 'server' || n.type === 'internet') return true
  const k = view.value.k
  if (n.type === 'project') return k > 0.32
  if (n.type === 'ai' || n.type === 'webhook' || n.type === 'backup') return k > 0.4
  return k > 0.85
}
/** Badges (WAF hits, bans, CVEs, malware, certificate expiry) from the threat map; only non-zero values, servers always, others when zoomed in. */
function badgeText(n: TopoNode): string {
  const b = props.badges?.get(n.id)
  if (!b || (n.type !== 'server' && view.value.k < 0.9 && props.focusId !== n.id)) return ''
  const nf = new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 })
  const parts: string[] = []
  if (b.waf) parts.push(`${t('cc.badge.waf')} ${nf.format(b.waf)}`)
  if (b.bans) parts.push(`${t('cc.badge.bans')} ${nf.format(b.bans)}`)
  if (b.cves) parts.push(`${t('cc.badge.cves')} ${b.cves}`)
  if (b.malware) parts.push(`${t('cc.badge.malware')} ${b.malware}`)
  if (b.certDays !== null && b.certDays < 30) parts.push(`${t('cc.badge.cert')} ${b.certDays} ${t('cc.badge.d')}`)
  return parts.join(' · ')
}
const nodeLabel = (n: TopoNode) => `${n.label}, ${t(`world.type.${n.type}`)}, ${t(`world.status.${n.status}`)}`
const tipRows = computed(() => (hoverNode.value ? metricRows(hoverNode.value, t as never, 4) : []))
const tipStyle = computed(() => {
  const h = hover.value
  if (!h) return {}
  const flip = h.sx > size.value.w - 260
  return { left: `${flip ? h.sx - 248 : h.sx + 16}px`, top: `${Math.max(8, Math.min(h.sy + 14, size.value.h - 150))}px` }
})
const groupTransform = computed(() => `translate(${view.value.x.toFixed(2)} ${view.value.y.toFixed(2)}) scale(${view.value.k.toFixed(4)})`)
const NS = (n: TopoNode) => shapeOf(n.type, props.layout.pos.get(n.id)?.r ?? 10)
</script>

<template>
  <div ref="root" class="canvas" :class="{ panning }">
    <svg
      ref="svg" class="svg" role="group" :aria-label="t('world.aria.canvas', { count: nodes.length })"
      :style="{ '--ik': (1 / view.k).toFixed(4) }"
      @pointerdown="onDown" @pointermove="onMove" @pointerup="onUp" @pointercancel="onUp" @wheel.prevent="onWheel" @click="onBackgroundClick"
    >
      <defs>
        <pattern id="w-grid" width="80" height="80" patternUnits="userSpaceOnUse">
          <path d="M80 0H0V80" fill="none" class="grid-line" />
        </pattern>
        <radialGradient id="w-core"><stop offset="0%" class="core-a" /><stop offset="100%" class="core-b" /></radialGradient>
      </defs>
      <g :transform="groupTransform">
        <rect x="-6000" y="-6000" width="12000" height="12000" fill="url(#w-grid)" class="grid" pointer-events="none" />
        <g class="guides" pointer-events="none" aria-hidden="true">
          <template v-for="(o, i) in layout.orbits" :key="`o${i}`">
            <circle v-if="o.type === 'server' || o.type === 'project'" :cx="o.cx" :cy="o.cy" :r="o.r * (o.type === 'server' ? 1.15 : 1.3)" fill="url(#w-core)" :opacity="o.type === 'server' ? 0.85 : 0.5" />
            <circle :cx="o.cx" :cy="o.cy" :r="o.r" class="orbit" :class="`o-${o.type}`" />
          </template>
          <template v-if="layout.outer > 0">
            <circle cx="0" cy="0" :r="layout.outer" class="outer" />
            <circle cx="0" cy="0" :r="layout.outer + 26" class="outer-ticks" />
          </template>
        </g>
        <g class="edges" aria-hidden="true">
          <path
            v-for="e in visibleEdges" :key="e.id" :d="edgeD(e)" class="edge"
            :class="[`k-${e.kind}`, `s-${e.status}`, { dim: related && !edgeRelated(e), hot: related && edgeRelated(e) }]"
          />
        </g>
        <g ref="particleLayer" class="particles" aria-hidden="true" pointer-events="none" />
        <g class="nodes">
          <g
            v-for="n in nodes" :key="n.id" class="node" :class="[`t-${n.type}`, `s-${n.status}`, { dim: related && !related.has(n.id), focus: focusId === n.id }]"
            :transform="`translate(${(pos.get(n.id)?.x ?? 0).toFixed(1)} ${(pos.get(n.id)?.y ?? 0).toFixed(1)})`"
            tabindex="0" role="button" :aria-label="nodeLabel(n)" :aria-pressed="focusId === n.id"
            @click.stop="onNodeClick(n.id)" @keydown="onNodeKey($event, n.id)"
            @pointerenter="showHover($event, n.id)" @pointermove="showHover($event, n.id)" @pointerleave="hover = null"
            @focus="showFocusHover(n.id)" @blur="hover = null"
          >
            <circle v-if="n.status === 'warning' || n.status === 'critical'" class="halo" :class="{ pulse: n.status === 'critical' || nodes.length <= 150 }" :r="(pos.get(n.id)?.r ?? 10) + 7" />
            <circle class="hit" :r="(pos.get(n.id)?.r ?? 10) + 10" />
            <circle class="fring" :r="(pos.get(n.id)?.r ?? 10) + 8" />
            <path class="body" :d="NS(n).outline" />
            <path v-if="NS(n).inner" class="inner" :d="NS(n).inner" />
            <g class="badge" :transform="`translate(${(pos.get(n.id)?.r ?? 10) * 0.8} ${-(pos.get(n.id)?.r ?? 10) * 0.8})`">
              <circle r="5.6" />
              <path :d="STATUS_GLYPH[n.status]" />
            </g>
            <text v-if="showLabel(n)" class="label" :class="{ strong: n.type === 'server' || n.type === 'internet' }" text-anchor="middle" :y="(pos.get(n.id)?.r ?? 10) + 15">{{ n.label }}</text>
            <text v-if="badgeText(n)" class="nb" text-anchor="middle" :y="(pos.get(n.id)?.r ?? 10) + (showLabel(n) ? 28 : 14)">{{ badgeText(n) }}</text>
          </g>
        </g>
      </g>
    </svg>

    <div v-if="hoverNode" class="tip" :style="tipStyle" role="status">
      <div class="tip-head"><strong>{{ hoverNode.label }}</strong></div>
      <div class="tip-sub">{{ t(`world.type.${hoverNode.type}`) }} · <span :class="`tx-${hoverNode.status}`">{{ t(`world.status.${hoverNode.status}`) }}</span></div>
      <dl v-if="tipRows.length"><template v-for="r in tipRows" :key="r.key"><dt>{{ r.label }}</dt><dd>{{ r.value }}</dd></template></dl>
    </div>

    <div class="zoom" role="group" :aria-label="t('world.zoom.group')">
      <button type="button" :aria-label="t('world.zoom.in')" :title="t('world.zoom.in')" @click="zoomBy(1.4)"><ZoomIn :size="18" aria-hidden="true" /></button>
      <button type="button" :aria-label="t('world.zoom.out')" :title="t('world.zoom.out')" @click="zoomBy(1 / 1.4)"><ZoomOut :size="18" aria-hidden="true" /></button>
      <button type="button" class="fit" :title="t('world.zoom.fit')" @click="fit()"><Maximize2 :size="16" aria-hidden="true" /><span>{{ t('world.zoom.fit') }}</span></button>
    </div>
    <WorldLegend v-if="!panelOpen" class="legend" />
  </div>
</template>

<style scoped>
.canvas { position: relative; width: 100%; height: 100%; overflow: hidden; touch-action: none; cursor: grab; background: var(--w-canvas); }
.canvas.panning { cursor: grabbing; }
.svg { width: 100%; height: 100%; display: block; user-select: none; -webkit-user-select: none; outline: none; }
.grid-line { stroke: var(--w-grid); stroke-width: 1; }
.core-a { stop-color: var(--w-glow); stop-opacity: 0.5; }
.core-b { stop-color: var(--w-glow); stop-opacity: 0; }

.orbit { fill: none; stroke: var(--w-line); stroke-width: 1; stroke-dasharray: 2 7; opacity: 0.55; vector-effect: non-scaling-stroke; }
.orbit.o-server { opacity: 0.8; stroke-dasharray: 1 9; stroke-width: 1.4; }
.outer { fill: none; stroke: var(--w-line); stroke-width: 1.2; opacity: 0.6; vector-effect: non-scaling-stroke; }
.outer-ticks { fill: none; stroke: var(--w-line); stroke-width: 7; stroke-dasharray: 1 11; opacity: 0.35; transform-origin: 0 0; animation: spin 240s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }

.edge { fill: none; stroke-linecap: round; vector-effect: non-scaling-stroke; transition: opacity 0.3s; }
.edge.k-contains { stroke: var(--w-line); stroke-width: 1; opacity: 0.55; }
.edge.k-routes_to, .edge.k-sends_to, .edge.k-uses, .edge.k-replicates_to, .edge.k-triggers { stroke: var(--w-link); stroke-width: 1.2; opacity: 0.38; }
.edge.k-replicates_to { stroke-dasharray: 6 5; opacity: 0.2; }
.edge.k-uses { opacity: 0.25; }
.edge.k-uses { stroke-dasharray: 2 4; }
.edge.s-warning { stroke: var(--w-warn); opacity: 0.7; }
.edge.s-critical { stroke: var(--w-crit); opacity: 0.85; stroke-width: 1.6; }
.edge.hot { opacity: 0.95; stroke-width: 1.8; }
.edge.dim { opacity: 0.05; }

.pt { fill: var(--w-spark); }
.pt.s-warning { fill: var(--w-warn); }
.pt.s-critical { fill: var(--w-crit); }

.node { cursor: pointer; outline: none; transition: opacity 0.3s; --c: var(--w-ok); }
.node.s-warning { --c: var(--w-warn); }
.node.s-critical { --c: var(--w-crit); }
.node.s-unknown { --c: var(--w-unknown); }
.node.dim { opacity: 0.16; }
.node .body { fill: var(--w-node); stroke: var(--c); stroke-width: 1.8; stroke-linejoin: round; transition: stroke-width 0.15s; }
.node.t-server .body { stroke-width: 2.4; fill: var(--w-node-strong); filter: drop-shadow(0 0 6px color-mix(in srgb, var(--c) 60%, transparent)); }
.node .inner { fill: none; stroke: var(--c); stroke-width: 1.3; opacity: 0.85; stroke-linecap: round; stroke-linejoin: round; }
.node .hit { fill: transparent; }
.node .fring { fill: none; stroke: var(--w-focus); stroke-width: 2.5; opacity: 0; stroke-dasharray: 5 4; }
.node:focus-visible .fring, .node.focus .fring { opacity: 1; }
.node:hover .body, .node.focus .body { stroke-width: 3; }
.node .badge circle { fill: var(--w-node-strong); stroke: var(--c); stroke-width: 1.4; }
.node .badge path { fill: none; stroke: var(--c); stroke-width: 1.5; stroke-linecap: round; stroke-linejoin: round; }
.node .halo { fill: var(--c); opacity: 0.14; transform-box: fill-box; transform-origin: center; pointer-events: none; }
.node.s-critical .halo { opacity: 0.2; }
.pulse { animation: pulse 2.4s ease-in-out infinite; }
.node.s-critical .pulse { animation-duration: 1.5s; }
@keyframes pulse { 0%, 100% { transform: scale(0.9); opacity: 0.12; } 50% { transform: scale(1.35); opacity: 0.32; } }

.label { fill: var(--w-text); font-size: calc(11px * var(--ik)); paint-order: stroke; stroke: var(--w-canvas-solid); stroke-width: calc(3.2px * var(--ik)); stroke-linejoin: round; pointer-events: none; font-family: var(--font); }
.nb { fill: var(--w-warn); font-size: calc(9.5px * var(--ik)); paint-order: stroke; stroke: var(--w-canvas-solid); stroke-width: calc(3px * var(--ik)); pointer-events: none; font-family: var(--mono); }
.label.strong { font-weight: 650; font-size: calc(12.5px * var(--ik)); }

.tip { position: absolute; z-index: 5; width: 15.5rem; padding: 0.6rem 0.75rem; border: 1px solid var(--w-line-strong); border-radius: 10px; background: var(--w-panel); color: var(--w-text); box-shadow: 0 10px 30px rgb(0 0 0 / 0.35); backdrop-filter: blur(8px); pointer-events: none; font-size: 0.8125rem; }
.tip-sub { color: var(--w-text-2); margin: 0.1rem 0 0.35rem; }
.tip dl { display: grid; grid-template-columns: auto 1fr; gap: 0.15rem 0.75rem; margin: 0; }
.tip dt { color: var(--w-text-2); }
.tip dd { margin: 0; text-align: right; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.tx-ok { color: var(--w-ok); } .tx-warning { color: var(--w-warn); } .tx-critical { color: var(--w-crit); } .tx-unknown { color: var(--w-unknown); }

.zoom { position: absolute; left: 0.75rem; bottom: 0.75rem; display: flex; gap: 0.35rem; z-index: 4; }
.zoom button { display: inline-flex; align-items: center; gap: 0.4rem; min-width: 2.75rem; min-height: 2.75rem; justify-content: center; padding: 0 0.7rem; border: 1px solid var(--w-line-strong); border-radius: 10px; background: var(--w-panel); color: var(--w-text); cursor: pointer; font: inherit; font-size: 0.8125rem; backdrop-filter: blur(8px); }
.zoom button:hover { border-color: var(--w-accent); color: var(--w-accent); }
.zoom button:focus-visible { outline: 2px solid var(--w-focus); outline-offset: 2px; }
.legend { position: absolute; right: 0.75rem; bottom: 0.75rem; z-index: 3; }
@media (max-width: 759px) { .legend { display: none; } .zoom .fit span { display: none; } .zoom .fit { min-width: 2.75rem; } }

@media (prefers-reduced-motion: reduce) {
  .pulse, .outer-ticks { animation: none; }
  .node, .edge { transition: none; }
}
</style>
