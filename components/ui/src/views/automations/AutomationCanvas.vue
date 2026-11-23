<script setup lang="ts">
import { computed, nextTick, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plug, Globe, Bell, Sparkles, UserCheck, GitBranch, Zap, Webhook, Clock, Plus, Minus, Maximize2, ZoomIn } from 'lucide-vue-next'
import { usePanZoom } from '@/composables/usePanZoom'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import { STEP_TYPES, triggerSummary, type StepType } from './steps'
import { NODE_H, NODE_W, buildGraph, edgeMid, edgePath, type GNode } from './graph'
import type { AutomationDefinition, S } from '@/api/types'

/**
 * Node canvas: trigger and steps as cards joined by curved edges (conditions branch into yes/no), pan and zoom,
 * "+" on edges to insert a step, optional per-node run results (replay). Nodes are focusable buttons in flow order
 * (Enter selects, arrow keys follow the edges, Delete removes); the list view is the text alternative.
 */
const props = defineProps<{ definition: Pick<AutomationDefinition, 'trigger' | 'steps'>; selected?: string; readonly?: boolean; results?: Record<string, S['StepRun']>; height?: string }>()
const emit = defineEmits<{ select: [id: string]; insert: [after: number, type: StepType]; remove: [id: string] }>()
const { t } = useI18n()
const uid = useId()

const g = computed(() => buildGraph(props.definition))
const byId = computed(() => new Map(g.value.nodes.map((n) => [n.id, n])))
const icons = { api: Plug, http: Globe, notify: Bell, ai: Sparkles, approval: UserCheck, condition: GitBranch } as const
const triggerIcons = { event: Zap, webhook: Webhook, schedule: Clock } as const

const pz = usePanZoom()
const host = ref<HTMLElement | null>(null)
const fit = () => pz.fit(g.value.width, g.value.height, host.value)
onMounted(() => { void nextTick(fit) })
watch(() => g.value.nodes.length, () => void nextTick(fit))

function title(n: GNode) {
  if (n.kind === 'trigger') return t(`automations.trigger_${props.definition.trigger.type}`)
  const s = props.definition.steps[n.index]
  return s.name || t(`automations.step.${s.type}`)
}
/** One-line summary of what the node does (raw configuration values, not translated). */
function summary(n: GNode): string {
  if (n.kind === 'trigger') return triggerSummary(props.definition.trigger)
  const s = props.definition.steps[n.index]
  const c = s.config as Record<string, unknown>
  if (s.type === 'api') return String(c.operationId ?? '')
  if (s.type === 'http') return `${c.method ?? ''} ${String(c.url ?? '').replace(/^https?:\/\//, '')}`
  if (s.type === 'notify') return `${c.channel ?? ''} → ${c.to ?? ''}`
  if (s.type === 'ai') return String(c.task ?? '')
  if (s.type === 'approval') return String(c.message ?? '')
  return String(c.expression ?? '')
}
const subtitle = (n: GNode) => (n.kind === 'trigger' ? summary(n) : props.definition.steps[n.index].name ? t(`automations.step.${n.kind}`) : summary(n))
const result = (n: GNode) => props.results?.[n.id]

// Keyboard: arrows follow edges (down = next, up = previous, left/right = neighbour in the same row), Delete removes a step.
const focusNode = (id?: string) => id && document.getElementById(`${uid}-${id}`)?.focus()
function onKey(e: KeyboardEvent, n: GNode) {
  const out = g.value.edges.filter((x) => x.from === n.id)
  const inn = g.value.edges.filter((x) => x.to === n.id)
  const row = g.value.nodes.filter((x) => x.depth === n.depth).sort((a, b) => a.x - b.x)
  const at = row.indexOf(n)
  const map: Record<string, string | undefined> = { ArrowDown: out[0]?.to, ArrowUp: inn[0]?.from, ArrowRight: row[at + 1]?.id, ArrowLeft: row[at - 1]?.id }
  if (e.key in map) { e.preventDefault(); focusNode(map[e.key]) }
  else if ((e.key === 'Delete' || e.key === 'Backspace') && !props.readonly && n.index >= 0) { e.preventDefault(); emit('remove', n.id) }
}

const picker = ref<string>()
function insert(after: number, type: StepType) { picker.value = undefined; emit('insert', after, type) }
const endAfter = computed(() => g.value.nodes.filter((n) => n.index >= 0).length - 1)
const lastNode = computed(() => g.value.nodes.find((n) => n.index === props.definition.steps.length - 1) ?? g.value.nodes[0])
const tail = computed(() => lastNode.value ? { x: lastNode.value.x + NODE_W / 2, y: lastNode.value.y + NODE_H + (lastNode.value.kind === 'condition' ? 56 : 28) } : undefined)
</script>

<template>
  <div class="cv-wrap">
    <div
      ref="host" class="cv" :style="{ height: height ?? '30rem' }" data-pan="1" role="group" :aria-label="t('automations.canvas.label')"
      @wheel="pz.handlers.onWheel" @pointerdown="pz.handlers.onPointerDown" @pointermove="pz.handlers.onPointerMove" @pointerup="pz.handlers.onPointerUp" @pointercancel="pz.handlers.onPointerUp"
    >
      <div class="plane" :style="{ ...pz.style.value, width: `${g.width}px`, height: `${g.height + 80}px` }">
        <svg class="edges" :width="g.width" :height="g.height + 80" aria-hidden="true">
          <g v-for="(e, i) in g.edges" :key="i">
            <path :d="edgePath(byId.get(e.from)!, byId.get(e.to)!)" class="edge" :class="e.branch" />
            <text v-if="e.branch" class="branch" :class="e.branch" :x="byId.get(e.from)!.x + NODE_W / 2 + (e.branch === 'yes' ? -10 : 10)" :y="byId.get(e.from)!.y + NODE_H + 22" :text-anchor="e.branch === 'yes' ? 'end' : 'start'">{{ t(`automations.canvas.${e.branch}`) }}</text>
          </g>
        </svg>

        <button
          v-for="n in g.nodes" :id="`${uid}-${n.id}`" :key="n.id" type="button" class="node" :class="[`k-${n.kind}`, { sel: selected === n.id }, result(n) && `r-${result(n)!.status}`]"
          :style="{ left: `${n.x}px`, top: `${n.y}px`, width: `${NODE_W}px`, height: `${NODE_H}px` }" :aria-pressed="selected === n.id" @click="emit('select', n.id)" @keydown="onKey($event, n)"
        >
          <span class="ic"><component :is="n.kind === 'trigger' ? triggerIcons[definition.trigger.type] : icons[n.kind]" :size="18" aria-hidden="true" /></span>
          <span class="tx">
            <strong class="truncate">{{ title(n) }}</strong>
            <span class="small muted truncate">{{ subtitle(n) }}</span>
          </span>
          <span v-if="result(n)" class="res">
            <StatusBadge kind="step" :value="result(n)!.status" />
            <span v-if="result(n)!.durationMs != null" class="small muted tabular">{{ `${result(n)!.durationMs} ms` }}</span>
          </span>
        </button>

        <template v-if="!readonly">
          <template v-for="(e, i) in g.edges" :key="`p${i}`">
            <button
              v-if="e.insertAfter !== undefined" type="button" class="plus" :aria-label="t('automations.canvas.insert')" :aria-expanded="picker === `e${i}`"
              :style="{ left: `${edgeMid(byId.get(e.from)!, byId.get(e.to)!).x}px`, top: `${edgeMid(byId.get(e.from)!, byId.get(e.to)!).y}px` }" @click="picker = picker === `e${i}` ? undefined : `e${i}`"
            ><Plus :size="14" aria-hidden="true" /></button>
            <ul v-if="picker === `e${i}`" class="picker" role="menu" :style="{ left: `${edgeMid(byId.get(e.from)!, byId.get(e.to)!).x + 16}px`, top: `${edgeMid(byId.get(e.from)!, byId.get(e.to)!).y - 8}px` }">
              <li v-for="x in STEP_TYPES" :key="x" role="none"><button type="button" role="menuitem" @click="insert(e.insertAfter!, x)"><component :is="icons[x]" :size="14" aria-hidden="true" /> {{ t(`automations.step.${x}`) }}</button></li>
            </ul>
          </template>
          <template v-if="tail">
            <button type="button" class="plus" :aria-label="t('automations.canvas.insert')" :aria-expanded="picker === 'tail'" :style="{ left: `${tail.x}px`, top: `${tail.y}px` }" @click="picker = picker === 'tail' ? undefined : 'tail'"><Plus :size="14" aria-hidden="true" /></button>
            <ul v-if="picker === 'tail'" class="picker" role="menu" :style="{ left: `${tail.x + 16}px`, top: `${tail.y - 8}px` }">
              <li v-for="x in STEP_TYPES" :key="x" role="none"><button type="button" role="menuitem" @click="insert(endAfter, x)"><component :is="icons[x]" :size="14" aria-hidden="true" /> {{ t(`automations.step.${x}`) }}</button></li>
            </ul>
          </template>
        </template>
      </div>

      <div class="tools" role="toolbar" :aria-label="t('automations.canvas.zoom')">
        <button type="button" :aria-label="t('automations.canvas.zoom_in')" @click="pz.zoomBy(1.2, host)"><Plus :size="16" aria-hidden="true" /></button>
        <button type="button" :aria-label="t('automations.canvas.zoom_out')" @click="pz.zoomBy(1 / 1.2, host)"><Minus :size="16" aria-hidden="true" /></button>
        <button type="button" :aria-label="t('automations.canvas.fit')" :title="t('automations.canvas.fit')" @click="fit"><Maximize2 :size="16" aria-hidden="true" /></button>
      </div>
    </div>
    <p class="small muted hint"><ZoomIn :size="14" aria-hidden="true" /> {{ t('automations.canvas.hint') }}</p>
  </div>
</template>

<style scoped>
.cv-wrap { display: grid; gap: var(--sp-2); min-width: 0; }
.cv { position: relative; overflow: hidden; border: 1px solid var(--border); border-radius: var(--radius-l); touch-action: none; cursor: grab; background-color: var(--surface-2); background-image: radial-gradient(var(--border) 1px, transparent 1px); background-size: 20px 20px; }
.cv:active { cursor: grabbing; }
.plane { position: absolute; left: 0; top: 0; transform-origin: 0 0; }
.edges { position: absolute; left: 0; top: 0; overflow: visible; pointer-events: none; }
.edge { fill: none; stroke: var(--border-strong); stroke-width: 2; }
.edge.yes { stroke: var(--ok); }
.edge.no { stroke: var(--text-3); stroke-dasharray: 5 4; }
.branch { font-size: 12px; font-weight: 650; fill: var(--text-2); }
.branch.yes { fill: var(--ok); }
.node { position: absolute; display: flex; align-items: center; gap: var(--sp-3); padding: 0 var(--sp-3); text-align: left; background: var(--surface); border: 1px solid var(--border-strong); border-left-width: 4px; border-radius: var(--radius); box-shadow: var(--shadow-1); cursor: pointer; transition: box-shadow var(--ease), border-color var(--ease); }
.node:hover { box-shadow: var(--shadow-2); }
.node.sel { border-color: var(--accent); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 28%, transparent); }
.node:focus-visible { outline: 2px solid var(--focus); outline-offset: 3px; }
.k-trigger { border-left-color: var(--accent); }
.k-condition { border-left-color: var(--warn); }
.ic { flex: none; display: grid; place-items: center; width: 2rem; height: 2rem; border-radius: var(--radius-s); background: var(--accent-soft); color: var(--accent); }
.k-condition .ic { background: color-mix(in srgb, var(--warn) 14%, var(--surface)); color: var(--warn); }
.tx { display: grid; min-width: 0; flex: 1; line-height: 1.3; }
.res { position: absolute; left: 0; right: 0; top: calc(100% + 4px); display: flex; gap: var(--sp-2); align-items: center; justify-content: center; }
.r-succeeded { border-left-color: var(--ok); }
.r-failed { border-left-color: var(--danger); background: color-mix(in srgb, var(--danger) 6%, var(--surface)); }
.r-waiting_approval, .r-running { border-left-color: var(--warn); }
.r-skipped, .r-pending { opacity: 0.6; }
.plus { position: absolute; width: 1.5rem; height: 1.5rem; margin: -0.75rem 0 0 -0.75rem; display: grid; place-items: center; padding: 0; border-radius: 50%; border: 1px solid var(--border-strong); background: var(--surface); color: var(--text-2); cursor: pointer; }
.plus:hover, .plus[aria-expanded="true"] { background: var(--accent-fill); color: var(--on-accent); border-color: var(--accent-fill); }
.plus:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.picker { position: absolute; z-index: 5; margin: 0; padding: var(--sp-1); list-style: none; background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow-2); display: grid; min-width: 10rem; }
.picker button { all: unset; box-sizing: border-box; display: flex; align-items: center; gap: var(--sp-2); width: 100%; min-height: 2rem; padding: 0 var(--sp-2); border-radius: var(--radius-s); cursor: pointer; font-size: var(--fs-s); }
.picker button:hover, .picker button:focus-visible { background: var(--surface-2); }
.tools { position: absolute; right: var(--sp-3); bottom: var(--sp-3); display: grid; gap: 1px; background: var(--border); border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; box-shadow: var(--shadow-1); }
.tools button { display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border: 0; background: var(--surface); color: var(--text); cursor: pointer; }
.tools button:hover { background: var(--surface-2); }
.hint { display: flex; gap: var(--sp-1); align-items: center; margin: 0; }
</style>
