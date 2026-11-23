<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Ban, Bot, Bug, CircleAlert, FileKey, Info, KeyRound, Pause, Play, Radar, ShieldAlert, ShieldCheck, TriangleAlert, Unlock, Activity } from 'lucide-vue-next'
import { useWorld } from '@/composables/useWorld'
import { matchesFeed, type FeedRow } from './data/feed'
import { KIND_COLOR, kindOfEvent, topoIdOf } from './data/model'
import { countryName } from './geo/countries'
import DataState from './DataState.vue'

/** Right rail: live security events (newest first). Bursts arrive as one row with a count; pausing buffers new events. */
const w = useWorld()
const { t, te, locale } = useI18n()
const minSeverity = ref<'info' | 'warning' | 'critical'>('info')

const filter = computed(() => ({ kinds: w.filters.kinds as string[], minSeverity: minSeverity.value, serverId: w.filters.serverId, q: w.filters.q }))
const rows = computed(() => w.feed.rows.value.filter((r) => matchesFeed(r, filter.value, w.serverOf)).slice(0, 120))
const time = (iso: string) => new Date(iso).toLocaleTimeString(locale.value, { hour12: false })

const ICONS = { waf: ShieldCheck, ips: Ban, login: KeyRound, bot: Bot, scan: Radar, malware: Bug, cve: ShieldAlert, cert: FileKey } as const
const iconOf = (r: FeedRow) => (r.event.type === 'ips.unbanned' ? Unlock : r.event.type === 'summary' ? Activity : ICONS[(kindOfEvent(r.event.type) ?? 'waf') as keyof typeof ICONS] ?? Info)
const colorOf = (r: FeedRow) => { const k = kindOfEvent(r.event.type); return k && k in KIND_COLOR ? KIND_COLOR[k as keyof typeof KIND_COLOR] : 'var(--text-2)' }
const sevIcon = (s: string) => (s === 'critical' ? CircleAlert : s === 'warning' ? TriangleAlert : Info)
function message(r: FeedRow): string {
  const e = r.event
  const key = e.messageKey && te(e.messageKey) ? e.messageKey : `cc.event.${e.type}`
  return te(key) ? t(key, (e.params ?? {}) as Record<string, unknown>) : e.type
}
function originId(r: FeedRow): string | undefined {
  const o = r.event.origin
  if (!o?.country) return undefined
  const m = w.map.value?.origins
  return m?.find((x) => x.country === o.country && (o.asn == null || x.asn === o.asn))?.id
}
function focus(r: FeedRow) {
  const e = r.event
  if (e.target) { const ok = w.focusTarget(e.target.type, e.target.id); if (ok) return }
  const oid = originId(r)
  if (oid) w.select({ type: 'origin', id: oid })
}
const sourceLabel = computed(() => (w.feed.paused.value ? 'paused' : w.feed.source.value === 'live' ? 'live' : w.feed.source.value === 'demo' ? 'demo' : w.feed.source.value === 'pending' ? 'pending' : w.feed.state.value === 'reconnecting' ? 'reconnecting' : 'connecting'))
void topoIdOf
</script>

<template>
  <aside class="feed" :aria-label="t('cc.feed.title')">
    <header>
      <h2>{{ t('cc.feed.title') }}</h2>
      <span class="st" :class="sourceLabel" role="status"><i aria-hidden="true" />{{ t(`cc.feed.state.${sourceLabel}`) }}</span>
      <button type="button" class="ib" :aria-pressed="w.feed.paused.value" :aria-label="w.feed.paused.value ? t('cc.feed.resume') : t('cc.feed.pause')" :title="w.feed.paused.value ? t('cc.feed.resume') : t('cc.feed.pause')" @click="w.feed.togglePause()">
        <component :is="w.feed.paused.value ? Play : Pause" :size="16" aria-hidden="true" />
        <span v-if="w.feed.buffered.value" class="cnt cc-mono">{{ w.feed.buffered.value }}</span>
      </button>
    </header>
    <div class="fl">
      <label class="sel"><span class="sr">{{ t('cc.feed.min_severity') }}</span>
        <select v-model="minSeverity"><option value="info">{{ t('cc.feed.sev.info') }}</option><option value="warning">{{ t('cc.feed.sev.warning') }}</option><option value="critical">{{ t('cc.feed.sev.critical') }}</option></select>
      </label>
    </div>
    <DataState v-if="w.feed.source.value === 'pending'" source="pending" compact />
    <ol v-else class="rows" aria-live="off">
      <li v-if="!rows.length" class="empty">{{ t('cc.feed.empty') }}</li>
      <li v-for="r in rows" :key="r.key" :class="`sev-${r.event.severity}`">
        <button type="button" class="row" @click="focus(r)">
          <span class="t cc-mono">{{ time(r.event.time) }}</span>
          <span class="ic" :style="{ color: colorOf(r) }"><component :is="iconOf(r)" :size="15" aria-hidden="true" /></span>
          <span class="b">
            <span class="l1">
              <component :is="sevIcon(r.event.severity)" :size="12" class="sv" aria-hidden="true" /><span class="sr">{{ t(`cc.feed.sev.${r.event.severity}`) }}</span>
              <strong>{{ r.event.target?.label ?? '–' }}</strong>
              <span v-if="r.count > 1" class="x cc-mono">×{{ r.count }}</span>
            </span>
            <span class="l2">{{ message(r) }}</span>
            <span v-if="r.event.origin?.country || r.event.ruleId" class="l3 cc-mono">
              <template v-if="r.event.origin?.country">{{ countryName(r.event.origin.country, locale) }}<template v-if="r.event.origin.asn"> · {{ `AS${r.event.origin.asn}` }}</template></template>
              <template v-if="r.event.ruleId"> · {{ t('cc.feed.rule') }} {{ r.event.ruleId }}</template>
            </span>
          </span>
        </button>
        <RouterLink v-if="r.event.link" :to="r.event.link" class="go" :aria-label="t('cc.feed.open')" :title="t('cc.feed.open')">›</RouterLink>
      </li>
    </ol>
  </aside>
</template>

<style scoped>
.feed { display: flex; flex-direction: column; min-height: 0; height: 100%; background: var(--surface); border-left: 1px solid var(--border); }
header { display: flex; align-items: center; gap: var(--sp-2); padding: var(--sp-3); border-bottom: 1px solid var(--border); }
h2 { margin: 0; font-size: var(--fs-xs); letter-spacing: 0.1em; text-transform: uppercase; color: var(--text-2); flex: 1; }
.st { display: inline-flex; align-items: center; gap: 6px; font-size: var(--fs-xs); color: var(--text-2); }
.st i { width: 7px; height: 7px; border-radius: 50%; background: var(--text-3); }
.st.live i { background: var(--ok); box-shadow: 0 0 8px var(--ok); } .st.demo i { background: var(--warn); } .st.paused i { background: var(--text-2); } .st.reconnecting i { background: var(--warn); }
.ib { position: relative; width: var(--touch); height: var(--touch); display: grid; place-items: center; border: 1px solid var(--border); border-radius: var(--radius); background: none; color: var(--text); cursor: pointer; }
.ib:hover, .ib[aria-pressed='true'] { background: var(--accent-soft); border-color: var(--accent); }
.ib:focus-visible, .row:focus-visible, .go:focus-visible, select:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.cnt { position: absolute; top: -6px; right: -6px; min-width: 18px; padding: 0 4px; border-radius: 9px; background: var(--accent); color: var(--on-accent); font-size: 0.6875rem; text-align: center; }
.fl { padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); }
select { width: 100%; min-height: var(--control-h); background: var(--surface-2); color: var(--text); border: 1px solid var(--border-strong); border-radius: var(--radius); padding: 0 var(--sp-2); font: inherit; font-size: var(--fs-s); }
.rows { list-style: none; margin: 0; padding: 0; overflow: auto; flex: 1; scrollbar-width: thin; }
.rows > li { display: flex; align-items: stretch; border-bottom: 1px solid var(--border); border-left: 3px solid transparent; }
.rows > li.sev-warning { border-left-color: var(--warn); } .rows > li.sev-critical { border-left-color: var(--danger); background: color-mix(in srgb, var(--danger) 7%, transparent); }
.empty { padding: var(--sp-4); color: var(--text-2); font-size: var(--fs-s); }
.row { flex: 1; min-width: 0; display: grid; grid-template-columns: 4.1rem 1.1rem 1fr; gap: var(--sp-2); padding: var(--sp-2) var(--sp-2) var(--sp-2) var(--sp-3); border: 0; background: none; color: var(--text); font: inherit; text-align: left; cursor: pointer; }
.row:hover { background: var(--accent-soft); }
.t { font-size: var(--fs-xs); color: var(--text-2); padding-top: 2px; }
.ic { padding-top: 1px; }
.b { display: grid; gap: 1px; min-width: 0; font-size: var(--fs-s); }
.l1 { display: flex; align-items: center; gap: 6px; min-width: 0; }
.l1 strong { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.sv { flex: none; color: var(--text-2); }
.sev-critical .sv { color: var(--danger); } .sev-warning .sv { color: var(--warn); }
.x { padding: 0 6px; border: 1px solid var(--border-strong); border-radius: 999px; font-size: 0.6875rem; color: var(--accent); }
.l2 { color: var(--text-2); font-size: var(--fs-xs); }
.l3 { color: var(--text-3); font-size: 0.6875rem; }
.go { display: grid; place-items: center; width: 1.75rem; color: var(--text-2); text-decoration: none; font-size: var(--fs-l); }
.go:hover { color: var(--accent); background: var(--accent-soft); }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
</style>
