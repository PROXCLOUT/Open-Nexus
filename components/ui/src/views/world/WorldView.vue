<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ArrowLeft, Maximize, Minimize, Orbit, PanelRight, Radio, Search, Sparkles, FlaskConical, X } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { provideWorld } from '@/composables/useWorld'
import { useWorldKeys } from '@/composables/useWorldKeys'
import { reauthPrompt, approvalPrompt } from '@/api/gate'
import PlanConfirm from '@/components/ui/PlanConfirm.vue'
import PurgeNowDialog from '@/components/domain/PurgeNowDialog.vue'
import ToastHost from '@/components/ui/ToastHost.vue'
import ReauthDialog from '@/components/layout/ReauthDialog.vue'
import ApprovalDialog from '@/components/layout/ApprovalDialog.vue'
import AiPanel from '@/components/world/AiPanel.vue'
import LiveFeed from '@/components/world/LiveFeed.vue'
import SelectionPanel from '@/components/world/SelectionPanel.vue'
import LageView from '@/components/world/views/LageView.vue'
import InfraView from '@/components/world/views/InfraView.vue'
import SicherheitView from '@/components/world/views/SicherheitView.vue'
import KapazitaetView from '@/components/world/views/KapazitaetView.vue'
import GesundheitView from '@/components/world/views/GesundheitView.vue'
import { countryName } from '@/components/world/geo/countries'
import { KINDS, RANGES, VIEWS, type Kind } from '@/components/world/data/model'
import '@/components/world/world.css'

/**
 * Strategic command center: standalone (outside AppShell, no sidebar/top bar of the panel), fullscreen-capable, one shared
 * state (filters, selection) for all views. Esc leaves; the hosts for plan/re-auth dialogs are mounted here because AppShell is not.
 */
const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuth()
const { planDialog, closePlan, purgeDialog, closePurge, startPurge } = useDialogs()
const w = provideWorld()
const nf = (n: number | undefined) => new Intl.NumberFormat(locale.value).format(n ?? 0)

// ---- dark HUD regardless of the panel theme; restored on leave ----
let prevTheme: string | null = null
onMounted(() => { prevTheme = document.documentElement.getAttribute('data-theme'); document.documentElement.setAttribute('data-theme', 'dark'); document.title = `${t('world.title')} – ${t('app.name')}` })
onBeforeUnmount(() => { if (prevTheme) document.documentElement.setAttribute('data-theme', prevTheme); else document.documentElement.removeAttribute('data-theme') })

// ---- back to the panel ----
function back() {
  const prev = (router.options.history.state as { back?: string | null }).back
  void router.push(prev && !prev.startsWith('/world') && !prev.startsWith('/login') ? prev : '/')
}

// ---- panels ----
const narrow = ref(typeof window !== 'undefined' && window.innerWidth < 760)
const aiOpen = ref(false)
const feedOpen = ref(typeof window !== 'undefined' && window.innerWidth >= 1100)
const canAi = computed(() => auth.can('ai.use'))
const showSelection = computed(() => !!w.selection.value && (w.selectedOrigin.value || w.focusTopoId.value) && w.view.value !== 'infra')
function onResize() { narrow.value = window.innerWidth < 760 }
onMounted(() => window.addEventListener('resize', onResize))
onBeforeUnmount(() => window.removeEventListener('resize', onResize))
watch(narrow, (n) => { if (n) feedOpen.value = false })

// ---- search ----
const q = ref('')
const searchOpen = ref(false)
const results = computed(() => {
  const s = q.value.trim().toLowerCase()
  if (!s) return []
  const nodes = w.topo.topology.value.nodes
    .filter((n) => n.type !== 'internet' && (n.label.toLowerCase().includes(s) || n.id.toLowerCase().includes(s))).slice(0, 6)
    .map((n) => ({ key: n.id, label: n.label, sub: t(`world.type.${n.type}`), pick: () => w.select({ type: n.type === 'server' ? 'server' : 'target', id: n.id }) }))
  const origins = (w.map.value?.origins ?? [])
    .filter((o) => `${o.country} ${countryName(o.country, locale.value)} AS${o.asn ?? ''} ${o.asnName ?? ''}`.toLowerCase().includes(s)).slice(0, 5)
    .map((o) => ({ key: o.id, label: `${countryName(o.country, locale.value)}${o.asn ? ` AS${o.asn}` : ''}`, sub: t('cc.sel.origin'), pick: () => w.select({ type: 'origin', id: o.id }) }))
  return [...nodes, ...origins]
})
function pick(r: { pick: () => void }) { r.pick(); searchOpen.value = false; q.value = '' }

// ---- fullscreen ----
const fsSupported = typeof document !== 'undefined' && !!document.documentElement.requestFullscreen
const fullscreen = ref(false)
function onFs() { fullscreen.value = !!document.fullscreenElement }
async function toggleFs() { try { if (document.fullscreenElement) await document.exitFullscreen(); else await document.documentElement.requestFullscreen() } catch { /* denied */ } }
onMounted(() => document.addEventListener('fullscreenchange', onFs))
onBeforeUnmount(() => { document.removeEventListener('fullscreenchange', onFs); if (document.fullscreenElement) void document.exitFullscreen() })

useWorldKeys(() => ({ searchOpen: searchOpen.value, hasSelection: !!w.selection.value, aiOpen: aiOpen.value }), {
  search: () => { searchOpen.value = false },
  selection: () => w.clearSelection(),
  ai: () => { aiOpen.value = false },
  back,
})

// ---- filters ----
function toggleKind(k: Kind) { w.filters.kinds = w.filters.kinds.includes(k) ? w.filters.kinds.filter((x) => x !== k) : [...w.filters.kinds, k] }
const filtered = computed(() => w.filters.kinds.length > 0 || !!w.filters.serverId)
function resetFilters() { w.filters.kinds = []; w.filters.serverId = null }

// ---- one-sentence situation ----
const sentence = computed(() => {
  if (w.report.value) return w.report.value.summary.split(/(?<=[.!?])\s/)[0] ?? w.report.value.summary
  const s = w.threat.source.value
  if (s === 'loading') return t('world.loading')
  if (s === 'pending' || s === 'error' || !w.totals.value) return t('cc.sentence.pending')
  const tot = w.totals.value
  const an = w.anomalies.data.value?.length ?? 0
  return t('cc.sentence.line', { blocked: nf(tot.blocked), bans: nf(tot.bans), cves: nf(tot.criticalCves), anomalies: an, range: t(`cc.range.${w.filters.range}`) })
})
const viewIcon = (v: string) => v
void viewIcon
</script>

<template>
  <div class="cc" :class="{ narrow }">
    <header class="top">
      <button type="button" class="back" :title="t('cc.back_hint')" @click="back"><ArrowLeft :size="18" aria-hidden="true" /><span>{{ t('cc.back') }}</span><kbd>{{ 'Esc' }}</kbd></button>
      <h1><Orbit :size="18" aria-hidden="true" />{{ t('world.title') }}</h1>

      <nav class="views" :aria-label="t('cc.views')">
        <button v-for="v in VIEWS" :key="v" type="button" :aria-current="w.view.value === v ? 'page' : undefined" @click="w.view.value = v">{{ t(`cc.view.${v}`) }}</button>
      </nav>

      <div class="range" role="group" :aria-label="t('cc.range.label')">
        <button v-for="r in RANGES" :key="r" type="button" :aria-pressed="w.filters.range === r" @click="w.filters.range = r">{{ r }}</button>
        <button type="button" class="live" :aria-pressed="feedOpen" :title="t('cc.live_hint')" @click="feedOpen = !feedOpen"><Radio :size="14" aria-hidden="true" />{{ t('cc.live') }}</button>
      </div>

      <div class="search">
        <Search :size="15" aria-hidden="true" />
        <input v-model="q" type="search" role="combobox" :aria-expanded="searchOpen && results.length > 0" aria-controls="cc-results" aria-autocomplete="list" :placeholder="t('cc.search.ph')" :aria-label="t('world.search.label')"
          @input="searchOpen = true" @focus="searchOpen = true" @keydown.enter.prevent="results[0] && pick(results[0])" />
        <ul v-if="searchOpen && q.trim()" id="cc-results" class="results" role="listbox">
          <li v-for="r in results" :key="r.key" role="option" :aria-selected="false"><button type="button" @click="pick(r)"><span>{{ r.label }}</span><small>{{ r.sub }}</small></button></li>
          <li v-if="!results.length" class="none" role="option" aria-selected="false">{{ t('world.search.none') }}</li>
        </ul>
      </div>

      <div class="tools">
        <button v-if="canAi" type="button" class="ib" :aria-pressed="aiOpen" :aria-label="t('cc.ai.toggle')" :title="t('cc.ai.toggle')" @click="aiOpen = !aiOpen"><Sparkles :size="18" aria-hidden="true" /></button>
        <button v-if="narrow" type="button" class="ib" :aria-pressed="feedOpen" :aria-label="t('cc.feed.title')" @click="feedOpen = !feedOpen"><PanelRight :size="18" aria-hidden="true" /></button>
        <button v-if="fsSupported" type="button" class="ib" :aria-pressed="fullscreen" :aria-label="fullscreen ? t('cc.fs.exit') : t('cc.fs.enter')" :title="fullscreen ? t('cc.fs.exit') : t('cc.fs.enter')" @click="toggleFs"><component :is="fullscreen ? Minimize : Maximize" :size="18" aria-hidden="true" /></button>
      </div>
    </header>

    <div class="filters" role="group" :aria-label="t('cc.filter.label')">
      <span v-if="w.demoOn.value" class="demo" role="note"><FlaskConical :size="13" aria-hidden="true" />{{ t('cc.demo.banner') }}<button type="button" class="off" @click="w.setDemo(false)">{{ t('cc.demo.off') }}</button></span>
      <button v-else-if="w.demoAllowed" type="button" class="chip" @click="w.setDemo(true)"><FlaskConical :size="13" aria-hidden="true" />{{ t('cc.demo.on') }}</button>
      <span v-if="w.demoAllowed || w.demoOn.value" class="sep" aria-hidden="true" />
      <button v-for="k in KINDS" :key="k" type="button" class="chip" :aria-pressed="w.filters.kinds.includes(k)" @click="toggleKind(k)">{{ t(`cc.kind.${k}`) }}</button>
      <span class="sep" aria-hidden="true" />
      <label class="srv"><span class="sr">{{ t('cc.filter.server') }}</span>
        <select v-model="w.filters.serverId" :aria-label="t('cc.filter.server')">
          <option :value="null">{{ t('cc.filter.all_servers') }}</option>
          <option v-for="s in w.servers.value" :key="s.id" :value="s.id">{{ s.label }}</option>
        </select>
      </label>
      <button v-if="filtered" type="button" class="chip" @click="resetFilters"><X :size="13" aria-hidden="true" />{{ t('cc.filter.reset') }}</button>
    </div>
    <p class="sentence" role="status" aria-live="polite"><Sparkles v-if="w.report.value" :size="13" aria-hidden="true" />{{ sentence }}</p>

    <div class="main">
      <main class="stage" :aria-label="t(`cc.view.${w.view.value}`)">
        <LageView v-if="w.view.value === 'lage'" :panel-open="!!showSelection || aiOpen" />
        <InfraView v-else-if="w.view.value === 'infra'" />
        <SicherheitView v-else-if="w.view.value === 'sicherheit'" />
        <KapazitaetView v-else-if="w.view.value === 'kapazitaet'" />
        <GesundheitView v-else />
        <div class="overlays">
          <SelectionPanel v-if="showSelection" class="ov" />
          <AiPanel v-if="aiOpen && canAi" class="ov" @close="aiOpen = false" />
        </div>
      </main>
      <div v-show="feedOpen" class="rail"><LiveFeed /></div>
    </div>

    <PurgeNowDialog v-if="purgeDialog" :spec="purgeDialog" @close="closePurge" />
    <PlanConfirm v-if="planDialog" :title="planDialog.title" :request="planDialog.request" :initial-plan="planDialog.initialPlan" :approval="planDialog.approval" :purge-now="planDialog.purgeNow" @purge-now="startPurge" @close="closePlan" @done="(j) => planDialog?.onDone?.(j)" />
    <ReauthDialog v-if="reauthPrompt" :prompt="reauthPrompt" />
    <ApprovalDialog v-if="approvalPrompt" :key="approvalPrompt.id" :request="approvalPrompt" />
    <ToastHost />
  </div>
</template>

<style scoped>
.cc { position: fixed; inset: 0; display: flex; flex-direction: column; background: var(--bg); background-image: var(--bg-texture); color: var(--text); font-family: var(--font); z-index: 1; }
.top { display: flex; align-items: center; gap: var(--sp-3); padding: 0 var(--sp-3); min-height: 3.5rem; border-bottom: 1px solid var(--border); background: var(--glass); backdrop-filter: var(--glass-blur); box-shadow: var(--hl); z-index: 6; flex-wrap: nowrap; }
.back { display: inline-flex; align-items: center; gap: 6px; min-height: var(--touch); padding: 0 var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: none; color: var(--text); font: inherit; font-size: var(--fs-s); cursor: pointer; white-space: nowrap; }
.back:hover { border-color: var(--accent); color: var(--accent); box-shadow: var(--glow); }
kbd { font: 600 0.6875rem var(--mono); padding: 1px 5px; border: 1px solid var(--border-strong); border-radius: 4px; color: var(--text-2); }
h1 { margin: 0; display: flex; gap: 8px; align-items: center; font-size: var(--fs); letter-spacing: 0.1em; text-transform: uppercase; color: var(--accent); white-space: nowrap; }
.sentence { margin: 0; padding: var(--sp-2) var(--sp-3); display: flex; align-items: center; gap: 6px; font-size: var(--fs-s); color: var(--text); border-bottom: 1px solid var(--border); background: color-mix(in srgb, var(--surface) 70%, transparent); flex: none; }
.views, .range { display: flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; flex: none; }
.views button, .range button { min-height: var(--touch); padding: 0 var(--sp-3); border: 0; background: none; color: var(--text-2); font: inherit; font-size: var(--fs-s); cursor: pointer; white-space: nowrap; display: inline-flex; align-items: center; gap: 6px; }
.views button + button, .range button + button { border-left: 1px solid var(--border); }
.views button:hover, .range button:hover { color: var(--text); background: var(--accent-soft); }
.views button[aria-current='page'], .range button[aria-pressed='true'] { color: var(--accent); background: var(--accent-soft); box-shadow: inset 0 -2px 0 var(--accent); font-weight: 650; }
.range .live[aria-pressed='true'] svg { color: var(--ok); filter: drop-shadow(0 0 4px var(--ok)); }
.views button:focus-visible, .range button:focus-visible, .back:focus-visible, .ib:focus-visible, .chip:focus-visible, .off:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.search { position: relative; display: flex; align-items: center; gap: 6px; min-height: var(--touch); padding: 0 var(--sp-2); border: 1px solid var(--border-strong); border-radius: var(--radius); color: var(--text-2); width: 10rem; flex: none; }
.search:focus-within { outline: 2px solid var(--focus); }
.search input { flex: 1; min-width: 0; height: 100%; border: 0; outline: none; background: none; color: var(--text); font: inherit; font-size: var(--fs-s); }
.results { position: absolute; top: calc(100% + 4px); right: 0; width: 18rem; max-width: 90vw; margin: 0; padding: 4px; list-style: none; border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); box-shadow: var(--shadow-2); z-index: 20; }
.results button { width: 100%; min-height: 2.5rem; display: flex; justify-content: space-between; gap: var(--sp-2); align-items: center; padding: 0 var(--sp-2); border: 0; border-radius: var(--radius-s); background: none; color: var(--text); font: inherit; font-size: var(--fs-s); cursor: pointer; text-align: left; }
.results button:hover, .results button:focus-visible { background: var(--accent-soft); outline: none; }
.results small, .none { color: var(--text-2); padding: var(--sp-2); }
.tools { display: flex; gap: var(--sp-1); flex: none; }
.ib { width: var(--touch); height: var(--touch); display: grid; place-items: center; border: 1px solid var(--border); border-radius: var(--radius); background: none; color: var(--text); cursor: pointer; }
.ib:hover, .ib[aria-pressed='true'] { border-color: var(--accent); color: var(--accent); background: var(--accent-soft); }
.filters { display: flex; align-items: center; gap: var(--sp-2); padding: var(--sp-1) var(--sp-3); border-bottom: 1px solid var(--border); background: color-mix(in srgb, var(--surface) 80%, transparent); overflow-x: auto; flex: none; scrollbar-width: none; }
.chip { flex: none; display: inline-flex; align-items: center; gap: 6px; min-height: 2.25rem; padding: 0 var(--sp-3); border: 1px solid var(--border-strong); border-radius: 999px; background: none; color: var(--text-2); font: inherit; font-size: var(--fs-xs); cursor: pointer; }
.chip[aria-pressed='true'] { border-color: var(--accent); color: var(--text); background: var(--accent-soft); font-weight: 650; box-shadow: var(--glow); }
.chip:hover { border-color: var(--accent); }
.sep { width: 1px; height: 1.25rem; background: var(--border-strong); flex: none; }
.demo { flex: none; display: inline-flex; align-items: center; gap: 6px; padding: 0 var(--sp-3); min-height: 2.25rem; border: 1px dashed var(--warn); border-radius: 999px; color: var(--warn); font-size: var(--fs-xs); font-weight: 650; }
.off { border: 0; background: none; color: var(--text); text-decoration: underline; font: inherit; cursor: pointer; min-height: 2rem; }
.srv select { min-height: 2.25rem; background: var(--surface-2); color: var(--text); border: 1px solid var(--border-strong); border-radius: 999px; padding: 0 var(--sp-3); font: inherit; font-size: var(--fs-xs); }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
.main { flex: 1; min-height: 0; display: flex; }
.stage { position: relative; flex: 1; min-width: 0; overflow: hidden; }
.rail { width: 22rem; flex: none; min-height: 0; }
.overlays { position: absolute; top: var(--sp-3); right: var(--sp-3); bottom: var(--sp-3); display: flex; flex-direction: row-reverse; gap: var(--sp-3); pointer-events: none; z-index: 5; max-width: calc(100% - 1.5rem); }
.overlays > .ov { pointer-events: auto; align-self: flex-start; }
@media (max-width: 1099px) { .search { width: 9rem; } h1 { font-size: var(--fs-s); } .top { overflow-x: auto; scrollbar-width: none; } .top > * { flex: none; } .sentence { padding: var(--sp-1) var(--sp-3); white-space: normal; justify-content: flex-start; font-size: var(--fs-xs); } }
@media (max-width: 759px) {
  .top { gap: var(--sp-2); }
  .back span, .back kbd { display: none; } .back { padding: 0; width: var(--touch); justify-content: center; }
  h1 { display: none; } .tools { order: 1; } .views { order: 2; } .range { order: 3; } .search { order: 4; width: 10rem; }
  .rail { position: absolute; left: 0; right: 0; bottom: 0; top: 35%; width: auto; z-index: 8; border-top: 1px solid var(--border-strong); box-shadow: var(--shadow-2); }
  .overlays { left: var(--sp-2); right: var(--sp-2); top: auto; bottom: var(--sp-2); max-height: 62%; max-width: none; flex-direction: column-reverse; }
  .overlays > .ov { width: 100%; align-self: stretch; }
}
</style>
