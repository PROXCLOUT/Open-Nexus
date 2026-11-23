<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { ArrowLeft, ArrowRight, ExternalLink, X } from 'lucide-vue-next'
import type { TopoEdge, TopoNode } from '@/composables/useTopology'
import { STATUS_GLYPH, meterRows, metricRows } from './meta'

const props = defineProps<{ node: TopoNode; nodes: TopoNode[]; edges: TopoEdge[] }>()
const emit = defineEmits<{ focus: [id: string]; close: [] }>()
const { t } = useI18n()
const panel = ref<HTMLElement>()

const byId = computed(() => new Map(props.nodes.map((n) => [n.id, n])))
const connections = computed(() => {
  const out: { key: string; dir: 'out' | 'in'; kind: string; other: TopoNode }[] = []
  for (const e of props.edges) {
    const other = e.from === props.node.id ? byId.value.get(e.to) : e.to === props.node.id ? byId.value.get(e.from) : undefined
    if (other) out.push({ key: e.id, dir: e.from === props.node.id ? 'out' : 'in', kind: e.kind, other })
  }
  return out
})
const rows = computed(() => metricRows(props.node, t as never).filter((r) => !meterKeys.value.has(r.key)))
const meters = computed(() => meterRows(props.node, t as never))
const meterKeys = computed(() => new Set(meters.value.map((m) => m.key)))
const level = (r: number) => (r >= 0.9 ? 'crit' : r >= 0.75 ? 'warn' : 'ok')

watch(() => props.node.id, async () => { await nextTick(); panel.value?.focus({ preventScroll: true }) })
</script>

<template>
  <aside ref="panel" class="detail" tabindex="-1" :aria-label="t('world.detail.title')">
    <header>
      <div class="titles">
        <p class="kicker">{{ t(`world.type.${node.type}`) }}</p>
        <h2>{{ node.label }}</h2>
        <p class="state" :class="`s-${node.status}`">
          <svg viewBox="-8 -8 16 16" width="18" height="18" aria-hidden="true"><circle r="6.5" /><path :d="STATUS_GLYPH[node.status]" /></svg>
          {{ t(`world.status.${node.status}`) }}
        </p>
      </div>
      <button type="button" class="x" :aria-label="t('world.detail.close')" :title="t('world.detail.close')" @click="emit('close')"><X :size="18" aria-hidden="true" /></button>
    </header>

    <div v-if="meters.length" class="meters">
      <div v-for="m in meters" :key="m.key" class="meter">
        <div class="mt"><span>{{ m.label }}</span><strong>{{ m.text }}</strong></div>
        <div class="track" role="meter" :aria-label="m.label" :aria-valuemin="0" :aria-valuemax="100" :aria-valuenow="Math.round(m.ratio * 100)" :aria-valuetext="m.text">
          <div class="fill" :class="level(m.ratio)" :style="{ width: `${Math.max(m.ratio * 100, m.ratio > 0 ? 2 : 0)}%` }" />
        </div>
      </div>
    </div>

    <dl v-if="rows.length" class="facts"><template v-for="r in rows" :key="r.key"><dt>{{ r.label }}</dt><dd>{{ r.value }}</dd></template></dl>

    <h3>{{ t('world.detail.connections') }} <span class="count">{{ connections.length }}</span></h3>
    <p v-if="!connections.length" class="none">{{ t('world.detail.no_connections') }}</p>
    <ul v-else class="conn">
      <li v-for="c in connections" :key="c.key">
        <button type="button" @click="emit('focus', c.other.id)">
          <component :is="c.dir === 'out' ? ArrowRight : ArrowLeft" :size="14" aria-hidden="true" />
          <span class="rel">{{ t(`world.edge.${c.dir}.${c.kind}`) }}</span>
          <span class="nm">{{ c.other.label }}</span>
          <span class="dot" :class="`s-${c.other.status}`" :title="t(`world.status.${c.other.status}`)">{{ t(`world.status.${c.other.status}`) }}</span>
        </button>
      </li>
    </ul>

    <RouterLink class="open" :to="node.link"><ExternalLink :size="16" aria-hidden="true" />{{ t('world.detail.open') }}</RouterLink>
  </aside>
</template>

<style scoped>
.detail { position: absolute; top: 0.75rem; right: 0.75rem; bottom: 0.75rem; width: 21rem; z-index: 6; overflow: auto; padding: 1rem; border: 1px solid var(--w-line-strong); border-radius: 14px; background: var(--w-panel); color: var(--w-text); backdrop-filter: blur(12px); box-shadow: 0 10px 40px rgb(0 0 0 / 0.35); outline: none; animation: in 0.25s ease-out; }
@keyframes in { from { opacity: 0; transform: translateX(12px); } }
@media (max-width: 759px) { .detail { top: auto; left: 0.5rem; right: 0.5rem; bottom: 0.5rem; width: auto; max-height: 52%; } }
header { display: flex; justify-content: space-between; gap: 0.5rem; }
.kicker { margin: 0; font-size: 0.75rem; letter-spacing: 0.08em; text-transform: uppercase; color: var(--w-text-2); }
h2 { margin: 0.1rem 0 0.4rem; font-size: 1.15rem; overflow-wrap: anywhere; }
h3 { margin: 1rem 0 0.4rem; font-size: 0.8rem; letter-spacing: 0.06em; text-transform: uppercase; color: var(--w-text-2); }
.count { font-variant-numeric: tabular-nums; margin-left: 0.3rem; color: var(--w-accent); }
.x { flex: none; width: 2.75rem; height: 2.75rem; margin: -0.5rem -0.5rem 0 0; display: grid; place-items: center; border: 0; background: none; color: var(--w-text); border-radius: 10px; cursor: pointer; }
.x:hover { background: var(--w-hover); }
.x:focus-visible, .conn button:focus-visible, .open:focus-visible { outline: 2px solid var(--w-focus); outline-offset: 2px; }
.state { display: inline-flex; align-items: center; gap: 0.4rem; margin: 0; padding: 0.15rem 0.6rem 0.15rem 0.35rem; border: 1px solid var(--c); border-radius: 999px; font-weight: 600; font-size: 0.8125rem; color: var(--c); }
.state svg circle { fill: none; stroke: var(--c); stroke-width: 1.3; } .state svg path { fill: none; stroke: var(--c); stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
.s-ok { --c: var(--w-ok); } .s-warning { --c: var(--w-warn); } .s-critical { --c: var(--w-crit); } .s-unknown { --c: var(--w-unknown); }
.meters { display: grid; gap: 0.7rem; margin-top: 0.9rem; }
.mt { display: flex; justify-content: space-between; gap: 0.5rem; font-size: 0.8125rem; color: var(--w-text-2); }
.mt strong { color: var(--w-text); font-variant-numeric: tabular-nums; }
.track { height: 8px; margin-top: 0.3rem; border-radius: 999px; background: var(--w-track); overflow: hidden; }
.fill { height: 100%; border-radius: 999px; background: var(--w-accent); }
.fill.warn { background: var(--w-warn); } .fill.crit { background: var(--w-crit); }
.facts { display: grid; grid-template-columns: auto 1fr; gap: 0.3rem 0.9rem; margin: 0.9rem 0 0; font-size: 0.8125rem; }
.facts dt { color: var(--w-text-2); } .facts dd { margin: 0; text-align: right; overflow-wrap: anywhere; font-variant-numeric: tabular-nums; }
.none { margin: 0; color: var(--w-text-2); font-size: 0.8125rem; }
.conn { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.2rem; }
.conn button { width: 100%; min-height: 2.5rem; display: grid; grid-template-columns: auto auto 1fr auto; align-items: center; gap: 0.45rem; padding: 0.3rem 0.5rem; border: 1px solid transparent; border-radius: 8px; background: var(--w-hover); color: var(--w-text); font: inherit; font-size: 0.8125rem; text-align: left; cursor: pointer; }
.conn button:hover { border-color: var(--w-line-strong); }
.rel { color: var(--w-text-2); } .nm { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dot { font-size: 0.72rem; color: var(--c); border: 1px solid var(--c); border-radius: 999px; padding: 0 0.4rem; }
.open { display: inline-flex; align-items: center; gap: 0.5rem; margin-top: 1rem; min-height: 2.75rem; padding: 0 1rem; border-radius: 10px; background: var(--w-accent); color: var(--w-on-accent); font-weight: 650; text-decoration: none; }
.open:hover { filter: brightness(1.08); }
@media (prefers-reduced-motion: reduce) { .detail { animation: none; } }
</style>
