<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { AlertTriangle, Moon, RefreshCw, Search, Sun, Table2, Orbit } from 'lucide-vue-next'
import { LAYER_OF, loadTopology, problemNodes, useTopology, type Layer, type Topology } from '@/composables/useTopology'
import { hierarchy, layoutTopology } from '@/components/world/layout'
import { LAYERS } from '@/components/world/meta'
import WorldCanvas from '@/components/world/WorldCanvas.vue'
import WorldDetail from '@/components/world/WorldDetail.vue'
import WorldTable from '@/components/world/WorldTable.vue'
import { demoTopology } from './demo'

const { t, locale } = useI18n()
const route = useRoute()
const demoScale = computed(() => (route.query.demo === '2' ? 2 : route.query.demo === '1' ? 1 : 0))
const demo = computed(() => demoScale.value > 0)
let tick = 0
const source = (): Promise<Topology> => (demo.value ? Promise.resolve(demoTopology(tick++, demoScale.value)) : loadTopology())
const { topology, loading, error, updatedAt, refresh } = useTopology(source)
watch(demo, () => { void refresh() })

// ---- filters ----
const layersOn = ref<Record<Layer, boolean>>({ server: true, project: true, service: true, domain: true, extern: true })
const onlyProblems = ref(false)
const tableView = ref(false)
const LIGHT_KEY = 'nexus.world.light'
const light = ref(false)
try { light.value = localStorage.getItem(LIGHT_KEY) === '1' } catch { /* default dark */ }
watch(light, (v) => { try { localStorage.setItem(LIGHT_KEY, v ? '1' : '0') } catch { /* ignore */ } })

// ---- layout (memoized by structure; status changes do not move anything) ----
let lastSig = ''
let lastLayout = layoutTopology({ nodes: [], edges: [] })
const layout = computed(() => {
  const sig = topology.value.nodes.map((n) => `${n.id}>${n.parentId ?? ''}`).join('|')
  if (sig !== lastSig) { lastSig = sig; lastLayout = layoutTopology(topology.value) }
  return lastLayout
})
const order = computed(() => hierarchy(topology.value))
const byId = computed(() => new Map(topology.value.nodes.map((n) => [n.id, n])))

const visibleIds = computed(() => {
  const ids = new Set<string>()
  const keep = (id: string) => {
    for (let cur = byId.value.get(id); cur && !ids.has(cur.id); cur = cur.parentId ? byId.value.get(cur.parentId) : undefined) ids.add(cur.id)
  }
  for (const n of topology.value.nodes) {
    if (!layersOn.value[LAYER_OF[n.type]]) continue
    if (onlyProblems.value && n.status !== 'critical' && n.status !== 'warning') continue
    keep(n.id)
  }
  // ancestors may belong to a disabled layer; they stay as context only if their own layer is on
  for (const id of [...ids]) if (!layersOn.value[LAYER_OF[byId.value.get(id)!.type]]) ids.delete(id)
  return ids
})
const visibleRows = computed(() => order.value.filter((r) => visibleIds.value.has(r.node.id)))
const visibleNodes = computed(() => visibleRows.value.map((r) => r.node))
const visibleEdges = computed(() => topology.value.edges.filter((e) => visibleIds.value.has(e.from) && visibleIds.value.has(e.to)))

// ---- totals ----
const totals = computed(() => {
  const c = { server: 0, project: 0, service: 0, domain: 0 }
  for (const n of topology.value.nodes) {
    if (n.type === 'server') c.server++
    else if (n.type === 'project') c.project++
    else if (n.type === 'service' || n.type === 'database') c.service++
    else if (n.type === 'domain') c.domain++
  }
  return c
})
const problems = computed(() => problemNodes(topology.value))
const criticalCount = computed(() => problems.value.filter((n) => n.status === 'critical').length)

// ---- focus ----
const focusId = ref<string | null>(null)
const focusNode = computed(() => (focusId.value ? byId.value.get(focusId.value) : undefined))
watch(topology, () => { if (focusId.value && !byId.value.has(focusId.value)) focusId.value = null })
let cycle = -1
function cycleProblems() {
  if (!problems.value.length) return
  cycle = (cycle + 1) % problems.value.length
  // critical first; the visibility filters must not hide the target
  const n = problems.value[cycle]!
  layersOn.value = { ...layersOn.value, [LAYER_OF[n.type]]: true }
  focusId.value = n.id
}
function onKey(e: KeyboardEvent) {
  if (e.key !== 'Escape') return
  if (searchOpen.value) { searchOpen.value = false; return }
  if (focusId.value) { focusId.value = null; e.preventDefault() }
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))

// ---- search ----
const q = ref('')
const searchOpen = ref(false)
const results = computed(() => {
  const s = q.value.trim().toLowerCase()
  if (!s) return []
  return topology.value.nodes.filter((n) => n.label.toLowerCase().includes(s) || n.id.toLowerCase().includes(s)).slice(0, 8)
})
function pick(id: string) {
  const n = byId.value.get(id)
  if (n) layersOn.value = { ...layersOn.value, [LAYER_OF[n.type]]: true }
  focusId.value = id
  searchOpen.value = false
  q.value = ''
}

const time = computed(() => (updatedAt.value ? updatedAt.value.toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '–'))
</script>

<template>
  <section class="world" :class="light ? 'light' : 'dark'" :aria-label="t('world.title')">
    <header class="hud">
      <div class="brand">
        <Orbit :size="22" aria-hidden="true" />
        <div>
          <h1>{{ t('world.title') }}</h1>
          <p>{{ t('world.subtitle') }}</p>
        </div>
        <span v-if="demo" class="demo" role="note">{{ t('world.demo') }}</span>
      </div>
      <dl class="totals">
        <div><dt>{{ t('world.totals.servers') }}</dt><dd>{{ totals.server }}</dd></div>
        <div><dt>{{ t('world.totals.projects') }}</dt><dd>{{ totals.project }}</dd></div>
        <div><dt>{{ t('world.totals.services') }}</dt><dd>{{ totals.service }}</dd></div>
        <div><dt>{{ t('world.totals.domains') }}</dt><dd>{{ totals.domain }}</dd></div>
      </dl>
      <button type="button" class="problems" :class="{ bad: problems.length, crit: criticalCount }" :disabled="!problems.length" :aria-label="t('world.problems.cycle', { count: problems.length })" @click="cycleProblems">
        <AlertTriangle :size="18" aria-hidden="true" />
        <span class="pn">{{ problems.length }}</span>
        <span>{{ problems.length ? t('world.problems.label') : t('world.problems.none') }}</span>
      </button>
      <div class="tools">
        <span class="upd" role="status">{{ t('world.updated', { time }) }}</span>
        <button type="button" class="ib" :aria-label="t('world.refresh')" :title="t('world.refresh')" @click="refresh"><RefreshCw :size="17" aria-hidden="true" /></button>
        <button type="button" class="ib" :aria-pressed="light" :aria-label="light ? t('world.theme.to_dark') : t('world.theme.to_light')" :title="light ? t('world.theme.to_dark') : t('world.theme.to_light')" @click="light = !light">
          <component :is="light ? Moon : Sun" :size="17" aria-hidden="true" />
        </button>
      </div>
    </header>

    <div class="bar">
      <div class="search">
        <Search :size="16" aria-hidden="true" />
        <input
          v-model="q" type="search" role="combobox" :aria-expanded="searchOpen && results.length > 0" aria-controls="world-results" aria-autocomplete="list"
          :placeholder="t('world.search.placeholder')" :aria-label="t('world.search.label')"
          @input="searchOpen = true" @focus="searchOpen = true" @keydown.enter.prevent="results[0] && pick(results[0].id)"
        />
        <ul v-if="searchOpen && q.trim()" id="world-results" class="results" role="listbox" :aria-label="t('world.search.label')">
          <li v-for="n in results" :key="n.id" role="option" :aria-selected="false">
            <button type="button" @click="pick(n.id)"><span>{{ n.label }}</span><small>{{ t(`world.type.${n.type}`) }}</small></button>
          </li>
          <li v-if="!results.length" class="empty" role="option" aria-selected="false">{{ t('world.search.none') }}</li>
        </ul>
      </div>
      <div class="chips" role="group" :aria-label="t('world.filter.layers')">
        <button v-for="l in LAYERS" :key="l" type="button" class="chip" :aria-pressed="layersOn[l]" @click="layersOn[l] = !layersOn[l]">{{ t(`world.layer.${l}`) }}</button>
        <span class="sep" aria-hidden="true" />
        <button type="button" class="chip warn" :aria-pressed="onlyProblems" @click="onlyProblems = !onlyProblems">{{ t('world.filter.only_problems') }}</button>
        <button type="button" class="chip" :aria-pressed="tableView" @click="tableView = !tableView"><Table2 :size="15" aria-hidden="true" />{{ t('world.view.table') }}</button>
      </div>
    </div>

    <div class="stage">
      <div v-if="loading && !topology.nodes.length" class="msg" role="status">{{ t('world.loading') }}</div>
      <div v-else-if="error && !topology.nodes.length" class="msg err" role="alert">{{ t('world.error') }} <button type="button" class="chip" @click="refresh">{{ t('common.retry') }}</button></div>
      <template v-else>
        <WorldTable v-if="tableView" :rows="visibleRows" :edges="visibleEdges" :focus-id="focusId" @focus="focusId = $event" />
        <WorldCanvas v-else :nodes="visibleNodes" :edges="visibleEdges" :layout="layout" :focus-id="focusId" :panel-open="!!focusNode" @focus="focusId = $event" />
        <p v-if="!tableView && !focusNode" class="hint">{{ t('world.hint') }}</p>
        <WorldDetail v-if="focusNode" :node="focusNode" :nodes="topology.nodes" :edges="topology.edges" @focus="focusId = $event" @close="focusId = null" />
      </template>
    </div>
  </section>
</template>

<style scoped>
.world {
  /* World-specific tokens: independent of the app theme (dark canvas by default, light variant on request). */
  --w-canvas: radial-gradient(ellipse at 50% 45%, #0e2236 0%, #07111d 55%, #050b14 100%);
  --w-canvas-solid: #07111d; --w-panel: rgb(8 20 34 / 0.86); --w-panel-solid: #0a1a2b; --w-node: #0b1c2e; --w-node-strong: #0d2238;
  --w-text: #e6f1fb; --w-text-2: #a9bfd3; --w-accent: #5cd6ff; --w-on-accent: #04202e; --w-link: #5cd6ff; --w-spark: #bff0ff;
  --w-line: rgb(110 190 230 / 0.28); --w-line-strong: rgb(110 190 230 / 0.5); --w-grid: rgb(110 190 230 / 0.07); --w-glow: #2aa8e0;
  --w-ok: #4fe3a1; --w-warn: #ffc247; --w-crit: #ff7b7b; --w-unknown: #a3b4c7; --w-focus: #ffffff; --w-hover: rgb(110 190 230 / 0.12); --w-track: rgb(110 190 230 / 0.2);
  position: relative; display: flex; flex-direction: column; min-height: 36rem; height: calc(100dvh - var(--topbar-h) - 5.5rem);
  border: 1px solid var(--w-line-strong); border-radius: 16px; overflow: hidden; background: var(--w-canvas-solid); color: var(--w-text);
  box-shadow: 0 0 0 1px rgb(0 0 0 / 0.2), 0 20px 50px -20px rgb(0 20 40 / 0.6), inset 0 0 60px rgb(40 140 200 / 0.08);
}
.world.light {
  --w-canvas: radial-gradient(ellipse at 50% 45%, #fbfdff 0%, #e9f1f8 60%, #dce8f2 100%);
  --w-canvas-solid: #eaf2f9; --w-panel: rgb(255 255 255 / 0.9); --w-panel-solid: #f4f8fc; --w-node: #ffffff; --w-node-strong: #f1f7fc;
  --w-text: #10243a; --w-text-2: #43586d; --w-accent: #0b6aa2; --w-on-accent: #ffffff; --w-link: #1c7fb8; --w-spark: #0b6aa2;
  --w-line: rgb(20 90 140 / 0.3); --w-line-strong: rgb(20 90 140 / 0.5); --w-grid: rgb(20 90 140 / 0.08); --w-glow: #5cb8e6;
  --w-ok: #0b7a43; --w-warn: #8a5a00; --w-crit: #b3261e; --w-unknown: #56677a; --w-focus: #10243a; --w-hover: rgb(20 90 140 / 0.09); --w-track: rgb(20 90 140 / 0.16);
  box-shadow: 0 8px 30px -12px rgb(20 60 100 / 0.3);
}
.hud { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem 1.5rem; padding: 0.7rem 1rem; border-bottom: 1px solid var(--w-line); background: var(--w-panel-solid); }
.brand { display: flex; align-items: center; gap: 0.7rem; color: var(--w-accent); min-width: 0; flex-wrap: wrap; }
.brand h1 { margin: 0; font-size: 1.1rem; color: var(--w-text); letter-spacing: 0.02em; }
.brand p { margin: 0; font-size: 0.75rem; color: var(--w-text-2); }
.demo { padding: 0.15rem 0.6rem; border: 1px dashed var(--w-warn); border-radius: 999px; color: var(--w-warn); font-size: 0.75rem; font-weight: 650; }
.totals { display: flex; gap: 1.25rem; margin: 0; }
.totals div { display: grid; }
.totals dt { font-size: 0.7rem; letter-spacing: 0.08em; text-transform: uppercase; color: var(--w-text-2); }
.totals dd { margin: 0; font-size: 1.35rem; font-weight: 650; line-height: 1.15; font-variant-numeric: tabular-nums; color: var(--w-text); }
.problems { display: inline-flex; align-items: center; gap: 0.5rem; min-height: 2.75rem; padding: 0 0.9rem; border: 1px solid var(--w-line-strong); border-radius: 10px; background: transparent; color: var(--w-text-2); font: inherit; font-size: 0.8125rem; cursor: pointer; }
.problems .pn { font-size: 1.15rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.problems.bad { color: var(--w-warn); border-color: var(--w-warn); }
.problems.crit { color: var(--w-crit); border-color: var(--w-crit); }
.problems:disabled { cursor: default; }
.problems:not(:disabled):hover { background: var(--w-hover); }
.tools { margin-left: auto; display: flex; align-items: center; gap: 0.4rem; }
.upd { font-size: 0.75rem; color: var(--w-text-2); font-variant-numeric: tabular-nums; }
.ib { width: 2.75rem; height: 2.75rem; display: grid; place-items: center; border: 1px solid var(--w-line); border-radius: 10px; background: transparent; color: var(--w-text); cursor: pointer; }
.ib:hover { background: var(--w-hover); }
.bar { display: flex; flex-wrap: wrap; gap: 0.6rem 1rem; align-items: center; padding: 0.55rem 1rem; border-bottom: 1px solid var(--w-line); background: var(--w-panel-solid); }
.search { position: relative; display: flex; align-items: center; gap: 0.5rem; flex: 1 1 14rem; max-width: 22rem; min-height: 2.75rem; padding: 0 0.75rem; border: 1px solid var(--w-line-strong); border-radius: 10px; color: var(--w-text-2); background: var(--w-node); }
.search:focus-within { outline: 2px solid var(--w-focus); outline-offset: 1px; }
.search input { flex: 1; min-width: 0; height: 100%; border: 0; outline: none; background: transparent; color: var(--w-text); font: inherit; }
.search input::placeholder { color: var(--w-text-2); }
.results { position: absolute; top: calc(100% + 4px); left: 0; right: 0; z-index: 20; margin: 0; padding: 0.25rem; list-style: none; border: 1px solid var(--w-line-strong); border-radius: 10px; background: var(--w-panel-solid); box-shadow: 0 10px 30px rgb(0 0 0 / 0.4); }
.results button { width: 100%; min-height: 2.5rem; display: flex; justify-content: space-between; gap: 0.5rem; align-items: center; padding: 0 0.6rem; border: 0; border-radius: 6px; background: none; color: var(--w-text); font: inherit; cursor: pointer; text-align: left; }
.results button:hover, .results button:focus-visible { background: var(--w-hover); outline: none; }
.results small { color: var(--w-text-2); }
.results .empty { padding: 0.6rem; color: var(--w-text-2); }
.chips { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; }
.sep { width: 1px; height: 1.4rem; background: var(--w-line-strong); margin: 0 0.2rem; }
.chip { display: inline-flex; align-items: center; gap: 0.35rem; min-height: 2.75rem; padding: 0 0.85rem; border: 1px solid var(--w-line-strong); border-radius: 999px; background: transparent; color: var(--w-text-2); font: inherit; font-size: 0.8125rem; cursor: pointer; }
.chip[aria-pressed='true'] { background: color-mix(in srgb, var(--w-accent) 22%, transparent); border-color: var(--w-accent); color: var(--w-text); font-weight: 600; }
.chip.warn[aria-pressed='true'] { background: color-mix(in srgb, var(--w-warn) 22%, transparent); border-color: var(--w-warn); }
.chip:hover { border-color: var(--w-accent); }
:is(.chip, .problems, .ib):focus-visible { outline: 2px solid var(--w-focus); outline-offset: 2px; }
.stage { position: relative; flex: 1; min-height: 0; }
.msg { height: 100%; display: grid; place-content: center; justify-items: center; gap: 0.75rem; color: var(--w-text-2); }
.msg.err { color: var(--w-crit); }
.hint { position: absolute; left: 50%; top: 0.6rem; transform: translateX(-50%); margin: 0; padding: 0.2rem 0.8rem; border-radius: 999px; font-size: 0.75rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: var(--w-text-2); background: var(--w-panel); pointer-events: none; z-index: 2; max-width: calc(100% - 1.5rem); text-align: center; }
@media (max-width: 759px) {
  .hint, .upd, .brand p { display: none; }
  .world { height: calc(100dvh - var(--topbar-h) - 4.5rem); min-height: 28rem; }
  .hud { gap: 0.4rem 0.9rem; padding: 0.5rem 0.75rem; }
  .brand { flex: 1; } .tools { order: 2; margin-left: 0; } .totals { order: 3; gap: 0.9rem; } .problems { order: 4; margin-left: auto; }
  .totals dd { font-size: 1.1rem; } .demo { font-size: 0.68rem; }
  .bar { flex-wrap: nowrap; flex-direction: column; align-items: stretch; gap: 0.35rem; padding: 0.4rem 0.75rem; }
  .search { max-width: none; flex: none; }
  .chips { flex-wrap: nowrap; overflow-x: auto; padding-bottom: 2px; }
  .chip { flex: none; }
}
</style>
