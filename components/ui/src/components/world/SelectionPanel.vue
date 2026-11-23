<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Eye, ExternalLink, ShieldOff, Lock, X } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useWorld } from '@/composables/useWorld'
import { useWidget } from '@/composables/useWorldData'
import Sparkline from '@/components/ui/Sparkline.vue'
import Button from '@/components/ui/Button.vue'
import DataState from './DataState.vue'
import IpDialog from './actions/IpDialog.vue'
import WafExclusionDialog from './actions/WafExclusionDialog.vue'
import QuarantineDialog from './actions/QuarantineDialog.vue'
import { demoOriginDetail } from './data/demo'
import { countryName } from './geo/countries'
import { topoIdOf, type OriginDetail } from './data/model'

/** Detail panel for the selection (origin or server/target) with the operator actions. */
const w = useWorld()
const { t, locale } = useI18n()
const auth = useAuth()
const nf = (n: number | undefined) => new Intl.NumberFormat(locale.value).format(n ?? 0)

const sel = computed(() => w.selection.value)
const origin = computed(() => w.selectedOrigin.value)
const volume = computed(() => w.origins.value.find((o) => o.id === origin.value?.id)?.volume ?? origin.value?.requests ?? 0)

// ---- origin detail ----
const unmask = ref<{ reason: string } | null>(null)
const askReason = ref(false)
const reasonText = ref('')
const detail = useWidget<OriginDetail>({
  demoOn: w.demoOn, deps: () => [origin.value?.id, w.filters.range, unmask.value?.reason],
  real: async () => {
    if (!origin.value) throw new Error('none')
    const q = unmask.value ? { range: w.filters.range, unmask: true, reason: unmask.value.reason } : { range: w.filters.range }
    return unwrap(api.GET('/security/threat-map/origins/{originId}', { params: { path: { originId: origin.value.id }, query: query(q) } }))
  },
  demo: () => (origin.value ? demoOriginDetail(origin.value, w.demoTopo.value, w.filters.range) : undefined),
})
watch(() => sel.value?.id, () => { unmask.value = null; askReason.value = false })
const canIp = computed(() => auth.can('security.ip.read'))
const series = computed(() => (detail.data.value?.timeline ?? []).map((p) => p.blocked ?? 0))

function submitUnmask() {
  if (reasonText.value.trim().length < 5) return
  unmask.value = { reason: reasonText.value.trim() }
  askReason.value = false
}
const ipDialog = ref<string | null>(null)
const isFullIp = (ip: string) => !ip.includes('/') && !ip.includes('*') && !/\.0$/.test(ip)

// ---- target detail ----
const target = computed(() => {
  if (!sel.value || (sel.value.type !== 'server' && sel.value.type !== 'target')) return null
  const node = w.topoById.value.get(sel.value.id)
  const stats = w.map.value?.targets.find((x) => topoIdOf(x.type, x.id) === sel.value!.id)
  const cap = w.capacity.data.value?.find((c) => `server:${c.nodeId}` === sel.value!.id)
  const origins = (w.map.value?.flows ?? []).filter((f) => topoIdOf(f.targetType, f.targetId) === sel.value!.id).reduce((m, f) => m.set(f.originId, (m.get(f.originId) ?? 0) + f.count), new Map<string, number>())
  const topOrigins = [...origins].sort((a, b) => b[1] - a[1]).slice(0, 5).map(([id, count]) => ({ id, count, o: w.map.value?.origins.find((o) => o.id === id) }))
  const chain: string[] = []
  for (let c = node; c; c = c.parentId ? w.topoById.value.get(c.parentId) : undefined) chain.push(c.id)
  const project = chain.find((id) => id.startsWith('project:'))
  return { node, stats, cap, topOrigins, project, projectLabel: project ? w.topoById.value.get(project)?.label ?? '' : '' }
})
const waf = ref(false)
const quarantine = ref(false)
const domainRaw = computed(() => (target.value?.node?.type === 'domain' ? target.value.node.id.replace(/^domain:/, '') : null))
const title = computed(() => (origin.value ? countryName(origin.value.country, locale.value) : target.value?.node?.label ?? ''))
const capSummary = computed(() => (target.value?.cap?.capacity.resources ?? []).map((r) => ({ id: r.resource, pct: r.allocatable > 0 ? Math.round((r.allocated / r.allocatable) * 100) : 0, status: r.status })))
</script>

<template>
  <aside v-if="sel && (origin || target)" class="sp" :aria-label="t('cc.sel.title')">
    <header>
      <div>
        <p class="kicker">{{ origin ? t('cc.sel.origin') : t(`world.type.${target?.node?.type ?? 'server'}`) }}</p>
        <h2>{{ title }} <small v-if="origin?.asn" class="mono">{{ `AS${origin.asn}` }}</small></h2>
        <p v-if="origin?.asnName" class="muted">{{ origin.asnName }}</p>
      </div>
      <button type="button" class="x" :aria-label="t('world.detail.close')" @click="w.clearSelection()"><X :size="18" aria-hidden="true" /></button>
    </header>

    <template v-if="origin">
      <dl class="stats">
        <div><dt>{{ t('cc.origin.volume') }}</dt><dd class="mono">{{ nf(volume) }}</dd></div>
        <div><dt>{{ t('cc.origin.blocked') }}</dt><dd class="mono">{{ nf(origin.blocked) }}</dd></div>
        <div><dt>{{ t('cc.origin.bans') }}</dt><dd class="mono">{{ nf(origin.bans) }}</dd></div>
      </dl>
      <DataState :source="detail.source.value" compact @retry="detail.reload()">
        <section v-if="series.length > 1"><h3>{{ t('cc.sel.timeline') }}</h3><Sparkline :points="series" :label="t('cc.timeline_label', { max: nf(Math.max(...series)) })" :width="280" :height="44" /></section>
        <section v-if="origin.topRules?.length">
          <h3>{{ t('cc.sel.rules') }}</h3>
          <ul class="kv"><li v-for="r in origin.topRules ?? []" :key="r.ruleId"><span class="mono">{{ r.ruleId }}</span><span class="mono">{{ nf(r.count) }}</span></li></ul>
        </section>
        <section v-if="detail.data.value?.asns?.length">
          <h3>{{ t('cc.sel.asns') }}</h3>
          <ul class="kv"><li v-for="a in detail.data.value.asns" :key="a.asn"><span><span class="mono">{{ `AS${a.asn}` }}</span> {{ a.name }}</span><span class="mono">{{ nf(a.requests) }}</span></li></ul>
        </section>
        <section v-if="detail.data.value?.targets?.length">
          <h3>{{ t('cc.sel.targets') }}</h3>
          <ul class="kv"><li v-for="x in detail.data.value.targets" :key="x.id"><button type="button" class="lnk" @click="w.focusTarget(x.type, x.id)">{{ x.label }}</button><span class="mono">{{ nf(x.blocked) }}</span></li></ul>
        </section>
        <section v-if="detail.data.value?.topIps?.length">
          <h3>{{ t('cc.sel.ips') }}</h3>
          <ul class="kv">
            <li v-for="ip in detail.data.value.topIps" :key="ip.ip">
              <span class="mono">{{ ip.ip }}<small v-if="ip.masked" class="muted"> {{ t('cc.sel.masked') }}</small></span>
              <span class="mono">{{ nf(ip.count) }}</span>
              <Button v-if="canIp && !ip.masked && isFullIp(ip.ip)" size="s" variant="ghost" :icon="Eye" @click="ipDialog = ip.ip">{{ t('cc.sel.ip_details') }}</Button>
            </li>
          </ul>
          <p v-if="canIp && !unmask" class="hintbox">
            <Lock :size="14" aria-hidden="true" /> {{ t('cc.sel.unmask_hint') }}
            <Button v-if="!askReason" size="s" variant="secondary" @click="askReason = true">{{ t('cc.sel.unmask') }}</Button>
          </p>
          <form v-if="askReason" class="reason" @submit.prevent="submitUnmask">
            <label>{{ t('cc.act.reason') }}<input v-model="reasonText" type="text" minlength="5" maxlength="200" required :placeholder="t('cc.sel.reason_ph')" /></label>
            <Button type="submit" size="s" variant="primary">{{ t('cc.sel.unmask_go') }}</Button>
          </form>
        </section>
      </DataState>
    </template>

    <template v-else-if="target">
      <dl v-if="target.stats" class="stats">
        <div><dt>{{ t('cc.kpi.blocked') }}</dt><dd class="mono">{{ nf(target.stats.blocked) }}</dd></div>
        <div><dt>{{ t('cc.kpi.detected') }}</dt><dd class="mono">{{ nf(target.stats.detected) }}</dd></div>
        <div><dt>{{ t('cc.kpi.bans') }}</dt><dd class="mono">{{ nf(target.stats.bans) }}</dd></div>
        <div><dt>{{ t('cc.heat.cves') }}</dt><dd class="mono">{{ nf((target.stats.cves?.critical ?? 0) + (target.stats.cves?.high ?? 0)) }}</dd></div>
        <div><dt>{{ t('cc.kpi.malwareFindings') }}</dt><dd class="mono">{{ nf(target.stats.malware) }}</dd></div>
      </dl>
      <p v-else class="muted">{{ t('cc.sel.no_stats') }}</p>
      <section v-if="capSummary.length">
        <h3>{{ t('cc.sel.capacity') }}</h3>
        <ul class="kv"><li v-for="c in capSummary" :key="c.id"><span>{{ t(`cc.cap.res.${c.id}`) }}</span><span class="mono">{{ c.pct }} % · {{ t(`cc.cap.status.${c.status}`) }}</span></li></ul>
      </section>
      <section v-if="target.topOrigins.length">
        <h3>{{ t('cc.sel.top_origins') }}</h3>
        <ul class="kv"><li v-for="o in target.topOrigins" :key="o.id"><button type="button" class="lnk" @click="w.select({ type: 'origin', id: o.id })">{{ countryName(o.o?.country, locale) }} <span class="mono">{{ o.o?.asn ? `AS${o.o.asn}` : '' }}</span></button><span class="mono">{{ nf(o.count) }}</span></li></ul>
      </section>
      <section v-if="auth.can('waf.manage') || auth.can('security.quarantine')" class="acts">
        <h3>{{ t('cc.sel.actions') }}</h3>
        <Button v-if="domainRaw && auth.can('waf.manage')" size="s" variant="secondary" :icon="ShieldOff" @click="waf = true">{{ t('cc.act.waf.open') }}</Button>
        <Button v-if="target.project && auth.can('security.quarantine')" size="s" variant="danger" :icon="Lock" @click="quarantine = true">{{ t('cc.act.quarantine.open') }}</Button>
      </section>
      <RouterLink v-if="target.node" :to="target.node.link" class="open"><ExternalLink :size="14" aria-hidden="true" /> {{ t('world.detail.open') }}</RouterLink>
    </template>

    <IpDialog v-if="ipDialog" :ip="ipDialog" :reason="unmask?.reason ?? ''" :demo="w.demoOn.value && detail.source.value === 'demo'" @close="ipDialog = null" />
    <WafExclusionDialog v-if="waf && domainRaw" :domain-id="domainRaw" :label="target?.node?.label ?? ''" :demo="w.demoOn.value && w.threat.source.value === 'demo'" @close="waf = false" />
    <QuarantineDialog v-if="quarantine && target?.project" :project-id="target.project.replace(/^project:/, '')" :label="target.projectLabel" :demo="w.demoOn.value && w.threat.source.value === 'demo'" @close="quarantine = false" />
  </aside>
</template>

<style scoped>
.sp { width: 22rem; max-width: 100%; max-height: 100%; overflow: auto; display: grid; gap: var(--sp-3); align-content: start; padding: var(--sp-4); background: color-mix(in srgb, var(--surface) 90%, transparent); border: 1px solid var(--border-strong); border-radius: var(--radius-l); box-shadow: var(--shadow-2), var(--hl); scrollbar-width: thin; }
header { display: flex; justify-content: space-between; gap: var(--sp-2); }
.sp :deep(.ds) { display: grid; gap: var(--sp-3); }
.kicker { margin: 0; font-size: var(--fs-xs); letter-spacing: 0.1em; text-transform: uppercase; color: var(--accent); }
h2 { margin: 2px 0; font-size: var(--fs-l); } h2 small { font-size: var(--fs-s); color: var(--text-2); font-weight: 500; }
h3 { margin: 0 0 var(--sp-1); font-size: var(--fs-xs); letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-2); font-weight: 600; }
.muted { color: var(--text-2); margin: 0; font-size: var(--fs-s); }
.mono { font-family: var(--mono-accent); font-variant-numeric: tabular-nums; }
.x { width: var(--touch); height: var(--touch); flex: none; display: grid; place-items: center; border: 1px solid var(--border); border-radius: var(--radius); background: none; color: var(--text); cursor: pointer; }
.x:hover { background: var(--accent-soft); } .x:focus-visible, .lnk:focus-visible, .open:focus-visible { outline: 2px solid var(--focus); }
.stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--sp-2); margin: 0; }
.stats dt { font-size: 0.6875rem; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-2); }
.stats dd { margin: 0; font-size: var(--fs-l); font-weight: 650; }
.kv { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; font-size: var(--fs-s); }
.kv li { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-2); min-height: 1.75rem; border-bottom: 1px solid var(--border); }
.lnk { background: none; border: 0; padding: 0; color: var(--accent); font: inherit; cursor: pointer; text-align: left; min-height: 1.75rem; }
.lnk:hover { text-decoration: underline; }
.hintbox { display: flex; flex-wrap: wrap; gap: var(--sp-2); align-items: center; margin: var(--sp-2) 0 0; font-size: var(--fs-xs); color: var(--text-2); }
.reason { display: grid; gap: var(--sp-2); margin-top: var(--sp-2); }
.reason label { display: grid; gap: 4px; font-size: var(--fs-xs); color: var(--text-2); }
.reason input { min-height: var(--control-h); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface-2); color: var(--text); padding: 0 var(--sp-2); font: inherit; }
.acts { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.acts h3 { flex-basis: 100%; }
.open { display: inline-flex; gap: 6px; align-items: center; color: var(--accent); font-size: var(--fs-s); }
</style>
