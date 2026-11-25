<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { TriangleAlert, Info } from 'lucide-vue-next'
import { useWorld } from '@/composables/useWorld'
import Sparkline from '@/components/ui/Sparkline.vue'
import WorldMap from '../WorldMap.vue'
import DataState from '../DataState.vue'
import { countryName } from '../geo/countries'
import { KIND_COLOR, KIND_DASH, KINDS, type Kind } from '../data/model'

const props = defineProps<{ panelOpen: boolean }>()
const w = useWorld()
const { t, te, locale } = useI18n()
const nf = (n: number | undefined) => new Intl.NumberFormat(locale.value).format(n ?? 0)

const tot = computed(() => w.totals.value)
const kpis = computed(() => [
  { k: 'blocked', v: tot.value?.blocked }, { k: 'detected', v: tot.value?.detected }, { k: 'bans', v: tot.value?.bans },
  { k: 'loginFailures', v: tot.value?.loginFailures }, { k: 'malwareFindings', v: tot.value?.malwareFindings }, { k: 'criticalCves', v: tot.value?.criticalCves },
])
const top = computed(() => w.origins.value.slice(0, 8))
const topMax = computed(() => top.value[0]?.volume || 1)
const series = computed(() => (w.map.value?.timeline ?? []).map((p) => p.blocked))
const anomalies = computed(() => w.anomalies.data.value ?? [])
const attribution = computed(() => w.map.value?.attribution ?? t('cc.legend.attribution'))
const quiet = computed(() => w.threat.source.value === 'live' && kpis.value.every((x) => !x.v) && !w.origins.value.length)
const geoNote = computed(() => w.map.value?.geoip && w.map.value.geoip !== 'ok')
const openByDefault = typeof window === 'undefined' || window.innerWidth >= 760
function explainKey(a: (typeof anomalies.value)[number]) {
  const k = a.explanationKey as { key?: string; params?: Record<string, unknown> } | null | undefined
  return a.explanation || (k?.key && te(k.key) ? t(k.key, k.params ?? {}) : t(`cc.anomaly.kind.${a.kind}`))
}
const dash = (k: Kind) => KIND_DASH[k] || undefined
void props
</script>

<template>
  <div class="lage">
    <DataState v-if="w.threat.source.value !== 'live' && w.threat.source.value !== 'demo'" class="full" :source="w.threat.source.value" @retry="w.threat.reload()" />
    <WorldMap v-else :panel-open="props.panelOpen" />

    <div class="col">
      <section class="panel kpi" :aria-label="t('cc.kpi.title')">
        <DataState :source="w.threat.source.value === 'live' ? 'live' : w.threat.source.value" compact>
          <dl>
            <div v-for="x in kpis" :key="x.k"><dt>{{ t(`cc.kpi.${x.k}`) }}</dt><dd class="mono">{{ nf(x.v) }}</dd></div>
          </dl>
        </DataState>
      </section>
      <section v-if="quiet" class="panel quiet" role="status">
        <strong>{{ t('cc.lage.quiet_title') }}</strong>
        <p class="small muted">{{ t('cc.lage.quiet_text') }}</p>
      </section>
      <details class="panel" :open="openByDefault">
        <summary>{{ t('cc.top_origins') }}</summary>
        <ol v-if="top.length" class="top">
          <li v-for="o in top" :key="o.id">
            <button type="button" :class="{ sel: w.selection.value?.type === 'origin' && w.selection.value.id === o.id }" :aria-pressed="w.selection.value?.type === 'origin' && w.selection.value.id === o.id" @click="w.select({ type: 'origin', id: o.id })">
              <span class="nm">{{ countryName(o.country, locale) }} <small class="mono">{{ o.asn ? `AS${o.asn}` : '' }}</small></span>
              <span class="bar" aria-hidden="true"><i :style="{ width: `${(o.volume / topMax) * 100}%` }" /></span>
              <span class="mono num">{{ nf(o.volume) }}</span>
            </button>
          </li>
        </ol>
        <p v-else class="muted">{{ t('cc.empty') }}</p>
      </details>
      <details v-if="anomalies.length" class="panel" :open="openByDefault">
        <summary><TriangleAlert :size="14" aria-hidden="true" /> {{ t('cc.anomalies', { count: anomalies.length }) }}</summary>
        <ul class="an">
          <li v-for="a in anomalies" :key="a.id">
            <button type="button" :class="`sv-${a.severity}`" @click="w.focusTarget(a.target.type, a.target.id) || w.focusRef(a.target.id)">
              <strong>{{ t(`cc.anomaly.kind.${a.kind}`) }}</strong>
              <span class="lbl">{{ a.target.label ?? a.target.id }}</span>
              <span class="exp">{{ explainKey(a) }}</span>
              <span class="mono small">{{ nf(a.value) }} / {{ nf(a.baseline) }}</span>
            </button>
          </li>
        </ul>
      </details>
    </div>

    <div class="bottom">
      <section class="panel legend" :aria-label="t('cc.legend.title')">
        <ul>
          <li v-for="k in KINDS" :key="k">
            <svg width="30" height="10" aria-hidden="true"><line x1="1" y1="5" x2="29" y2="5" :stroke="KIND_COLOR[k]" stroke-width="2.4" :stroke-dasharray="dash(k)" stroke-linecap="round" /></svg>
            {{ t(`cc.kind.${k}`) }}
          </li>
        </ul>
        <p class="small muted"><Info :size="12" aria-hidden="true" /> {{ t('cc.legend.bubble') }}</p>
        <p class="small muted attr">{{ attribution }}</p>
        <p v-if="geoNote" class="small warn">{{ t('cc.legend.geoip_unavailable') }}</p>
      </section>
      <section v-if="series.length > 1" class="panel tl" :aria-label="t('cc.timeline')">
        <span class="small muted">{{ t('cc.timeline') }}</span>
        <Sparkline :points="series" :label="t('cc.timeline_label', { max: nf(Math.max(...series)) })" :width="220" :height="40" />
      </section>
    </div>
  </div>
</template>

<style scoped>
.lage { position: absolute; inset: 0; }
.full { position: absolute; inset: 0; display: grid; place-content: center; }
.panel { background: color-mix(in srgb, var(--surface) 90%, transparent); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--hl); padding: var(--sp-3); pointer-events: auto; }
.col { position: absolute; top: var(--sp-3); left: var(--sp-3); width: 19rem; max-height: calc(100% - 9rem); overflow: auto; display: grid; gap: var(--sp-2); align-content: start; pointer-events: none; scrollbar-width: thin; }
.kpi dl { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--sp-2) var(--sp-3); margin: 0; }
.kpi dt { font-size: 0.6875rem; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-2); }
.kpi dd { margin: 0; font-size: var(--fs-l); font-weight: 650; color: var(--text); }
.mono { font-family: var(--mono-accent); font-variant-numeric: tabular-nums; }
summary { cursor: pointer; font-size: var(--fs-xs); letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-2); display: flex; gap: 6px; align-items: center; min-height: 1.5rem; }
summary:focus-visible { outline: 2px solid var(--focus); border-radius: 4px; }
.top, .an { list-style: none; margin: var(--sp-2) 0 0; padding: 0; display: grid; gap: 2px; }
.top button { width: 100%; display: grid; grid-template-columns: 1fr 3.5rem auto; gap: var(--sp-2); align-items: center; min-height: 2.25rem; padding: 0 var(--sp-2); border: 0; border-radius: var(--radius-s); background: none; color: var(--text); font: inherit; font-size: var(--fs-s); cursor: pointer; text-align: left; }
.top button:hover, .top button.sel { background: var(--accent-soft); }
.top button:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.nm small { color: var(--text-3); }
.bar { height: 4px; border-radius: 2px; background: var(--viz-track); overflow: hidden; }
.bar i { display: block; height: 100%; background: var(--series-1); border-radius: 2px; }
.num { min-width: 3.5rem; text-align: right; }
.an button { width: 100%; display: grid; gap: 2px; padding: var(--sp-2); border: 1px solid var(--border); border-left: 3px solid var(--warn); border-radius: var(--radius-s); background: none; color: var(--text); font: inherit; font-size: var(--fs-s); cursor: pointer; text-align: left; }
.an button.sv-critical { border-left-color: var(--danger); } .an button.sv-info { border-left-color: var(--accent); }
.an button:hover { background: var(--accent-soft); }
.an button:focus-visible { outline: 2px solid var(--focus); }
.lbl { color: var(--text-2); } .exp { color: var(--text-2); font-size: var(--fs-xs); }
.small { font-size: var(--fs-xs); } .muted { color: var(--text-2); } .warn { color: var(--warn); }
.bottom { position: absolute; left: var(--sp-3); bottom: var(--sp-3); display: flex; gap: var(--sp-2); align-items: flex-end; pointer-events: none; max-width: calc(100% - 5rem); }
.legend ul { list-style: none; margin: 0 0 var(--sp-1); padding: 0; display: flex; flex-wrap: wrap; gap: 2px var(--sp-3); font-size: var(--fs-xs); }
.legend li { display: flex; align-items: center; gap: 6px; }
.legend p { margin: 2px 0 0; display: flex; gap: 4px; align-items: center; }
.attr { max-width: 26rem; }
.tl { display: grid; gap: 2px; }
.quiet { display: grid; gap: var(--sp-1); } .quiet p { margin: 0; }
@media (max-width: 759px) {
  .col { width: calc(100% - 1.5rem); max-height: 44%; }
  .kpi dd { font-size: var(--fs); }
  .bottom { flex-direction: column; align-items: flex-start; max-width: calc(100% - 4rem); }
  .tl { display: none; }
  .legend ul { gap: 0 var(--sp-2); }
  .legend .small:not(.attr) { display: none; }
}
</style>
