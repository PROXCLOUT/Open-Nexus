<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, Table2 } from 'lucide-vue-next'
import { LAYER_OF, problemNodes, type Layer } from '@/composables/useTopology'
import { useWorld } from '@/composables/useWorld'
import { hierarchy, layoutTopology } from '../layout'
import { LAYERS } from '../meta'
import WorldCanvas from '../WorldCanvas.vue'
import WorldDetail from '../WorldDetail.vue'
import WorldTable from '../WorldTable.vue'

/** Orbital topology (existing canvas) with threat badges; selection is shared with the other views. */
const w = useWorld()
const { t } = useI18n()
const topology = w.topo.topology

const layersOn = ref<Record<Layer, boolean>>({ server: true, project: true, service: true, domain: true, extern: true })
const onlyProblems = ref(false)
const tableView = ref(false)

let lastSig = ''
let lastLayout = layoutTopology({ nodes: [], edges: [] })
const layout = computed(() => {
  const sig = topology.value.nodes.map((n) => `${n.id}>${n.parentId ?? ''}`).join('|')
  if (sig !== lastSig) { lastSig = sig; lastLayout = layoutTopology(topology.value) }
  return lastLayout
})
const order = computed(() => hierarchy(topology.value))
const byId = w.topoById
const visibleIds = computed(() => {
  const ids = new Set<string>()
  const keep = (id: string) => { for (let cur = byId.value.get(id); cur && !ids.has(cur.id); cur = cur.parentId ? byId.value.get(cur.parentId) : undefined) ids.add(cur.id) }
  for (const n of topology.value.nodes) {
    if (!layersOn.value[LAYER_OF[n.type]]) continue
    if (onlyProblems.value && n.status !== 'critical' && n.status !== 'warning') continue
    if (w.filters.serverId && w.serverOf(n.id) !== w.filters.serverId && n.id !== w.filters.serverId && n.type !== 'internet') continue
    keep(n.id)
  }
  for (const id of [...ids]) if (!layersOn.value[LAYER_OF[byId.value.get(id)!.type]]) ids.delete(id)
  return ids
})
const visibleRows = computed(() => order.value.filter((r) => visibleIds.value.has(r.node.id)))
const visibleNodes = computed(() => visibleRows.value.map((r) => r.node))
const visibleEdges = computed(() => topology.value.edges.filter((e) => visibleIds.value.has(e.from) && visibleIds.value.has(e.to)))
const problems = computed(() => problemNodes(topology.value))
const focusId = computed(() => w.focusTopoId.value)
const focusNode = computed(() => (focusId.value ? byId.value.get(focusId.value) : undefined))
function onFocus(id: string | null) {
  if (!id) { w.clearSelection(); return }
  w.select({ type: id.startsWith('server:') ? 'server' : 'target', id })
}
let cycle = -1
function cycleProblems() {
  if (!problems.value.length) return
  cycle = (cycle + 1) % problems.value.length
  const n = problems.value[cycle]!
  layersOn.value = { ...layersOn.value, [LAYER_OF[n.type]]: true }
  onFocus(n.id)
}
watch(topology, () => { if (focusId.value && !byId.value.has(focusId.value)) w.clearSelection() })
</script>

<template>
  <div class="infra world dark">
    <div class="bar">
      <div class="chips" role="group" :aria-label="t('world.filter.layers')">
        <button v-for="l in LAYERS" :key="l" type="button" class="chip" :aria-pressed="layersOn[l]" @click="layersOn[l] = !layersOn[l]">{{ t(`world.layer.${l}`) }}</button>
        <span class="sep" aria-hidden="true" />
        <button type="button" class="chip warn" :aria-pressed="onlyProblems" @click="onlyProblems = !onlyProblems">{{ t('world.filter.only_problems') }}</button>
        <button type="button" class="chip" :aria-pressed="tableView" @click="tableView = !tableView"><Table2 :size="15" aria-hidden="true" />{{ t('world.view.table') }}</button>
        <button type="button" class="chip" :class="{ bad: problems.length }" :disabled="!problems.length" :aria-label="t('world.problems.cycle', { count: problems.length })" @click="cycleProblems">
          <AlertTriangle :size="15" aria-hidden="true" />{{ problems.length }} {{ problems.length ? t('world.problems.label') : t('world.problems.none') }}
        </button>
      </div>
    </div>
    <div class="stage">
      <div v-if="w.topo.loading.value && !topology.nodes.length" class="msg" role="status">{{ t('world.loading') }}</div>
      <div v-else-if="w.topo.error.value && !topology.nodes.length" class="msg err" role="alert">{{ t('world.error') }} <button type="button" class="chip" @click="w.topo.refresh()">{{ t('common.retry') }}</button></div>
      <template v-else>
        <WorldTable v-if="tableView" :rows="visibleRows" :edges="visibleEdges" :focus-id="focusId" @focus="onFocus($event)" />
        <WorldCanvas v-else :nodes="visibleNodes" :edges="visibleEdges" :layout="layout" :focus-id="focusId" :panel-open="!!focusNode" :badges="w.badges.value" @focus="onFocus($event)" />
        <WorldDetail v-if="focusNode" :node="focusNode" :nodes="topology.nodes" :edges="topology.edges" @focus="onFocus($event)" @close="w.clearSelection()" />
      </template>
    </div>
  </div>
</template>

<style scoped>
.infra {
  --w-canvas: radial-gradient(ellipse at 50% 45%, #0e2236 0%, #07111d 55%, #050b14 100%);
  --w-canvas-solid: #07111d; --w-panel: rgb(8 20 34 / 0.86); --w-panel-solid: #0a1a2b; --w-node: #0b1c2e; --w-node-strong: #0d2238;
  --w-text: #e6f1fb; --w-text-2: #a9bfd3; --w-accent: #5cd6ff; --w-on-accent: #04202e; --w-link: #5cd6ff; --w-spark: #bff0ff;
  --w-line: rgb(110 190 230 / 0.28); --w-line-strong: rgb(110 190 230 / 0.5); --w-grid: rgb(110 190 230 / 0.07); --w-glow: #2aa8e0;
  --w-ok: #4fe3a1; --w-warn: #ffc247; --w-crit: #ff7b7b; --w-unknown: #a3b4c7; --w-focus: #ffffff; --w-hover: rgb(110 190 230 / 0.12); --w-track: rgb(110 190 230 / 0.2);
  position: absolute; inset: 0; display: flex; flex-direction: column; background: var(--w-canvas-solid); color: var(--w-text);
}
.bar { display: flex; padding: 0.4rem 0.75rem; border-bottom: 1px solid var(--w-line); background: var(--w-panel-solid); }
.chips { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; }
.sep { width: 1px; height: 1.4rem; background: var(--w-line-strong); margin: 0 0.2rem; }
.chip { display: inline-flex; align-items: center; gap: 0.35rem; min-height: 2.75rem; padding: 0 0.85rem; border: 1px solid var(--w-line-strong); border-radius: 999px; background: transparent; color: var(--w-text-2); font: inherit; font-size: 0.8125rem; cursor: pointer; }
.chip[aria-pressed='true'] { background: color-mix(in srgb, var(--w-accent) 22%, transparent); border-color: var(--w-accent); color: var(--w-text); font-weight: 600; }
.chip.warn[aria-pressed='true'] { background: color-mix(in srgb, var(--w-warn) 22%, transparent); border-color: var(--w-warn); }
.chip.bad { color: var(--w-warn); border-color: var(--w-warn); }
.chip:disabled { cursor: default; opacity: 0.7; }
.chip:hover:not(:disabled) { border-color: var(--w-accent); }
.chip:focus-visible { outline: 2px solid var(--w-focus); outline-offset: 2px; }
.stage { position: relative; flex: 1; min-height: 0; }
.msg { height: 100%; display: grid; place-content: center; justify-items: center; gap: 0.75rem; color: var(--w-text-2); }
.msg.err { color: var(--w-crit); }
@media (max-width: 759px) { .chips { flex-wrap: nowrap; overflow-x: auto; } .chip { flex: none; } }
</style>
