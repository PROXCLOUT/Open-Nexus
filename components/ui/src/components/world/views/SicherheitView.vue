<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CircleAlert, ShieldAlert } from 'lucide-vue-next'
import { useWorld } from '@/composables/useWorld'
import DataState from '../DataState.vue'
import { countryName } from '../geo/countries'
import { HEAT_COLUMNS, heatRows, topRules, type HeatColumn } from '../data/flows'

/**
 * Heatmap targets x kinds: one sequential hue (more = lighter on the dark surface), every cell prints its number, so color is never the only signal.
 * Columns are scaled on their own (blocked requests and CVEs are not comparable).
 */
const w = useWorld()
const { t, locale } = useI18n()
const nf = (n: number) => new Intl.NumberFormat(locale.value).format(n)

const rows = computed(() => (w.map.value ? heatRows(w.map.value).slice(0, 40) : []))
const colMax = computed(() => Object.fromEntries(HEAT_COLUMNS.map((c) => [c, Math.max(1, ...rows.value.map((r) => r.values[c]))])) as Record<HeatColumn, number>)
function cell(r: (typeof rows.value)[number], c: HeatColumn) {
  const v = r.values[c]
  const p = v <= 0 ? 0 : 0.14 + 0.74 * Math.sqrt(v / colMax.value[c])
  return { v, style: { background: p ? `color-mix(in oklab, var(--series-1) ${Math.round(p * 100)}%, var(--surface-2))` : 'transparent', color: p > 0.55 ? '#03121b' : 'var(--text)' } }
}
const rules = computed(() => (w.map.value ? topRules(w.map.value.origins, 8) : []))
const rulesMax = computed(() => rules.value[0]?.count || 1)
const origins = computed(() => w.origins.value.slice(0, 8))
const originMax = computed(() => origins.value[0]?.volume || 1)
const vulns = computed(() => [...(w.vulns.data.value ?? [])].sort((a, b) => Number(b.kev) - Number(a.kev) || (b.cvss?.score ?? 0) - (a.cvss?.score ?? 0)).slice(0, 8))
const sel = (id: string) => w.selection.value?.id === id
</script>

<template>
  <div class="cc-page">
    <div class="cc-grid top">
      <section class="cc-panel wide" :aria-label="t('cc.heat.title')">
        <h2>{{ t('cc.heat.title') }}</h2>
        <DataState :source="w.threat.source.value" :empty="w.threat.source.value !== 'loading' && !rows.length" @retry="w.threat.reload()">
          <div class="scroll">
            <table class="heat">
              <caption class="sr">{{ t('cc.heat.caption') }}</caption>
              <thead><tr><th scope="col">{{ t('cc.heat.target') }}</th><th v-for="c in HEAT_COLUMNS" :key="c" scope="col">{{ t(`cc.heat.${c}`) }}</th></tr></thead>
              <tbody>
                <tr v-for="r in rows" :key="r.id" :class="{ sel: sel(r.id) }">
                  <th scope="row"><button type="button" class="cc-link" :aria-pressed="sel(r.id)" @click="w.select({ type: r.id.startsWith('server:') ? 'server' : 'target', id: r.id })">{{ r.label }}</button><small>{{ t(`cc.target.${r.type}`) }}</small></th>
                  <td v-for="c in HEAT_COLUMNS" :key="c" class="cc-mono" :style="cell(r, c).style" :title="`${r.label}: ${t(`cc.heat.${c}`)} ${nf(r.values[c])}`">{{ cell(r, c).v ? nf(cell(r, c).v) : '·' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="note">{{ t('cc.heat.note') }}</p>
        </DataState>
      </section>

      <section class="cc-panel" :aria-label="t('cc.rules.title')">
        <h2>{{ t('cc.rules.title') }}</h2>
        <DataState :source="w.threat.source.value" compact :empty="w.threat.source.value !== 'loading' && !rules.length" @retry="w.threat.reload()">
          <ol class="bars">
            <li v-for="r in rules" :key="r.ruleId"><span class="cc-mono">{{ r.ruleId }}</span><span class="bar"><i :style="{ width: `${(r.count / rulesMax) * 100}%` }" /></span><span class="cc-mono n">{{ nf(r.count) }}</span></li>
          </ol>
        </DataState>
        <h2 class="gap">{{ t('cc.top_origins') }}</h2>
        <ol class="bars">
          <li v-for="o in origins" :key="o.id">
            <button type="button" class="cc-link" @click="w.select({ type: 'origin', id: o.id })">{{ countryName(o.country, locale) }} <small class="cc-mono">{{ o.asn ? `AS${o.asn}` : '' }}</small></button>
            <span class="bar"><i :style="{ width: `${(o.volume / originMax) * 100}%` }" /></span><span class="cc-mono n">{{ nf(o.volume) }}</span>
          </li>
        </ol>
      </section>
    </div>

    <section class="cc-panel" :aria-label="t('cc.vuln.title')">
      <h2><ShieldAlert :size="14" aria-hidden="true" />{{ t('cc.vuln.title') }}</h2>
      <DataState :source="w.vulns.source.value" :empty="w.vulns.source.value !== 'loading' && !vulns.length" @retry="w.vulns.reload()">
        <div class="scroll">
          <table class="vt">
            <thead><tr><th scope="col">{{ 'CVE' }}</th><th scope="col">{{ t('cc.vuln.title_col') }}</th><th scope="col">{{ t('cc.vuln.severity') }}</th><th scope="col">{{ 'CVSS' }}</th><th scope="col">{{ t('cc.vuln.affected') }}</th><th scope="col">{{ t('cc.vuln.fix') }}</th></tr></thead>
            <tbody>
              <tr v-for="v in vulns" :key="v.id">
                <td class="cc-mono">{{ v.id }} <span v-if="v.kev" class="kev"><CircleAlert :size="12" aria-hidden="true" />{{ 'KEV' }}</span></td>
                <td>{{ v.title }}</td>
                <td><span class="cc-status" :class="v.severity === 'critical' ? 'critical' : 'warning'"><CircleAlert :size="13" aria-hidden="true" />{{ t(`cc.vuln.sev.${v.severity}`) }}</span></td>
                <td class="cc-mono">{{ v.cvss?.score?.toFixed(1) ?? '–' }}</td>
                <td class="cc-mono">{{ v.affected.total }}</td>
                <td class="cc-mono">{{ v.fixedVersion ?? '–' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </DataState>
    </section>
  </div>
</template>

<style scoped>
.top { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); }
.wide { min-width: 0; }
.scroll { overflow-x: auto; }
.heat, .vt { width: 100%; border-collapse: separate; border-spacing: 0 2px; font-size: var(--fs-s); }
.heat th, .vt th { text-align: left; font-weight: 600; font-size: var(--fs-xs); letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-2); padding: 0 var(--sp-2) var(--sp-1); }
.heat thead th:not(:first-child) { text-align: right; }
.heat tbody th { font-weight: 500; padding: 0 var(--sp-2); text-transform: none; letter-spacing: 0; color: var(--text); white-space: nowrap; }
.heat tbody th small { display: block; color: var(--text-3); font-size: 0.6875rem; }
.heat td { text-align: right; padding: 0 var(--sp-3); height: 2.25rem; min-width: 4.5rem; border-radius: 4px; box-shadow: inset 0 0 0 2px var(--surface); }
.heat tr.sel th { box-shadow: inset 2px 0 0 var(--accent); }
.heat td:hover { outline: 1px solid var(--accent); }
.note { margin: var(--sp-2) 0 0; font-size: var(--fs-xs); color: var(--text-3); }
.bars { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
.bars li { display: grid; grid-template-columns: minmax(6rem, 9rem) 1fr 4rem; gap: var(--sp-2); align-items: center; min-height: 2rem; font-size: var(--fs-s); }
.bar { height: 6px; border-radius: 3px; background: var(--viz-track); overflow: hidden; }
.bar i { display: block; height: 100%; background: var(--series-1); border-radius: 3px; }
.n { text-align: right; }
.gap { margin-top: var(--sp-4); }
.vt td { padding: var(--sp-2); border-top: 1px solid var(--border); vertical-align: top; }
.kev { display: inline-flex; align-items: center; gap: 3px; margin-left: 6px; padding: 0 6px; border: 1px solid var(--danger); border-radius: 999px; color: var(--danger); font-size: 0.6875rem; font-weight: 700; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
@media (max-width: 1000px) { .top { grid-template-columns: 1fr; } }
@media (max-width: 759px) { .bars li { grid-template-columns: minmax(5rem, 7rem) 1fr 3.2rem; } }
</style>
