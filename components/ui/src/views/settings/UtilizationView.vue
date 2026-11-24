<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Gauge, Table2, SlidersHorizontal, Trophy } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad, query, ApiError } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { useTabQuery } from '@/composables/useTabQuery'
import { formatMetric, RANGES, type MetricName, type RangeId } from '@/utils/metrics'
import { buildChanges, getPath, hasChanges, setPath } from '@/utils/settingsForm'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import UtilizationPanel from '@/components/domain/UtilizationPanel.vue'
import SettingsFieldInput from '@/components/domain/SettingsFieldInput.vue'
import Card from '@/components/ui/Card.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Sparkline from '@/components/ui/Sparkline.vue'
import Badge from '@/components/ui/Badge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Einstellungen → Auslastung: graphs of the whole server or one node, breakdown tables per node / subscription / service, top consumers, thresholds. */
const { t, locale } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const tab = useTabQuery(computed(() => ['graphs', 'breakdown', ...(can('settings.read') ? ['thresholds'] : [])]))
const tabs = computed(() => [
  { id: 'graphs', label: t('util.tab.graphs'), icon: Gauge },
  { id: 'breakdown', label: t('util.tab.breakdown'), icon: Table2 },
  ...(can('settings.read') ? [{ id: 'thresholds', label: t('util.tab.thresholds'), icon: SlidersHorizontal }] : []),
])

const nodes = useLoad(() => unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 50, sort: 'name' }) } })).then((r) => r.items))
const nodeSel = ref('')
const graphIds = computed(() => (nodeSel.value ? [nodeSel.value] : (nodes.data.value ?? []).map((n) => n.id)))
const capacity = useLoad(() => unwrap(api.GET('/system/settings/{section}', { params: { path: { section: 'capacity' } } })).catch(() => null))
const warn = computed(() => Number((capacity.data.value as Record<string, unknown> | null)?.warnAtPct ?? 80))

// Breakdown
type By = 'node' | 'subscription' | 'service'
const by = ref<By>('node')
const metric = ref<MetricName>('cpu')
const range = ref<RangeId>('24h')
const METRICS: MetricName[] = ['cpu', 'memory', 'disk', 'net_in', 'net_out']
const bd = useLoad(() => unwrap(api.GET('/metrics/breakdown', { params: { query: { by: by.value, metric: metric.value, range: range.value, limit: 100 } } })))
watch([by, metric, range], () => void bd.reload())
const rows = computed(() => bd.data.value?.items ?? [])
const top = computed(() => rows.value.slice(0, 5))
const link = (r: S['MetricBreakdownRow']) => (r.scope === 'node' ? `/system/nodes/${r.id}` : r.scope === 'subscription' ? `/subscriptions/${r.id}` : `/services/${r.id}`)
const fmt = (v: number | null | undefined, unit: string) => formatMetric(v, unit, locale.value)

// Thresholds: the `capacity` section through the generic schema
const schema = useLoad(() => unwrap(api.GET('/system/settings/schema')).then((s) => s.sections.find((x) => x.id === 'capacity') ?? null))
const original = ref<Record<string, unknown>>({})
const draft = ref<Record<string, unknown>>({})
const version = ref(0)
const saving = ref(false)
const failure = ref('')
const errors = ref<Record<string, string>>({})
watch(() => capacity.data.value, (c) => { if (c) { original.value = JSON.parse(JSON.stringify(c)); draft.value = JSON.parse(JSON.stringify(c)); version.value = Number((c as { version?: number }).version ?? 0) } }, { immediate: true })
const fields = computed(() => schema.data.value?.fields ?? [])
const changes = computed(() => buildChanges(fields.value, original.value, draft.value))
const writable = computed(() => can('settings.manage'))
async function save() {
  saving.value = true
  failure.value = ''
  errors.value = {}
  try {
    const res = (await unwrap(api.PATCH('/system/settings/{section}', { params: { path: { section: 'capacity' } }, body: { version: version.value, changes: changes.value } }))) as Record<string, unknown>
    original.value = JSON.parse(JSON.stringify(res)); draft.value = JSON.parse(JSON.stringify(res)); version.value = Number(res.version ?? 0)
    push(t('util.saved'))
    void capacity.reload()
  } catch (e) {
    if (e instanceof ApiError && e.problem.code === 'settings.invalid' && typeof e.problem.params?.field === 'string') errors.value = { [e.problem.params.field]: errorMessage(e) }
    failure.value = errorMessage(e)
  } finally { saving.value = false }
}
const bar = (pct: number | null | undefined) => `${Math.min(100, Math.max(0, pct ?? 0))}%`
</script>

<template>
  <PageHeader :title="t('util.title')" :subtitle="t('util.subtitle')">
    <Button to="/system/settings" variant="ghost">{{ t('hub.all_settings') }}</Button>
  </PageHeader>
  <Tabs v-model="tab" :items="tabs" :label="t('util.title')" />

  <div class="stack gap" role="tabpanel">
    <template v-if="tab === 'graphs'">
      <LoadState :loading="nodes.loading.value" :error="nodes.error.value" :ready="!!nodes.data.value" :lines="6" @retry="nodes.reload()">
        <SelectField v-model="nodeSel" class="sel" :label="t('util.scope')" :hint="t('util.scope_hint')" :options="(nodes.data.value ?? []).map((n) => ({ value: n.id, label: n.name }))" :empty="t('util.all_nodes')" />
        <UtilizationPanel :key="nodeSel" scope="node" :ids="graphIds" :warn-at="warn" :height="260" />
      </LoadState>
    </template>

    <template v-else-if="tab === 'breakdown'">
      <Card :title="t('util.breakdown')">
        <div class="filters">
          <SelectField v-model="by" :label="t('util.by')" :hint="t('util.by_hint')" :options="(['node', 'subscription', 'service'] as const).map((v) => ({ value: v, label: t(`util.by_${v}`) }))" />
          <SelectField v-model="metric" :label="t('util.metric_label')" :hint="t('util.metric_hint')" :options="METRICS.map((m) => ({ value: m, label: t(`util.metric_${m}`) }))" />
          <SelectField v-model="range" :label="t('util.range')" :hint="t('util.range_hint')" :options="RANGES.map((r) => ({ value: r, label: t(`util.range_long_${r}`) }))" />
        </div>
        <LoadState :loading="bd.loading.value" :error="bd.error.value" :ready="!!bd.data.value" :lines="5" @retry="bd.reload()">
          <EmptyState v-if="!rows.length" :icon="Table2" :title="t('util.empty')" :text="t('util.empty_hint')" />
          <template v-else>
            <h3 class="h"><Trophy :size="16" aria-hidden="true" /> {{ t('util.top') }}</h3>
            <ol class="plain top">
              <li v-for="(r, i) in top" :key="r.id">
                <span class="rk mono">{{ i + 1 }}</span>
                <RouterLink :to="link(r)" class="entity-link grow">{{ r.label }}</RouterLink>
                <span class="mono">{{ fmt(r.current, r.unit) }}</span>
                <span class="track" aria-hidden="true"><span class="fill" :class="`lv-${r.status}`" :style="{ width: bar(r.pct ?? (top[0]?.current ? ((r.current ?? 0) / (top[0].current ?? 1)) * 100 : 0)) }" /></span>
              </li>
            </ol>
            <div class="scroll">
              <table class="tbl">
                <caption class="sr-only">{{ t('util.breakdown') }}</caption>
                <thead><tr>
                  <th scope="col">{{ t(`util.by_${by}`) }}</th><th scope="col" class="r">{{ t('util.col_now') }}</th><th scope="col" class="r">{{ t('util.avg') }}</th><th scope="col" class="r">{{ t('util.max') }}</th>
                  <th scope="col" class="r">{{ t('util.col_limit') }}</th><th scope="col">{{ t('util.col_share') }}</th><th scope="col">{{ t('util.col_trend') }}</th>
                </tr></thead>
                <tbody>
                  <tr v-for="r in rows" :key="r.id">
                    <th scope="row"><RouterLink :to="link(r)" class="entity-link">{{ r.label }}</RouterLink></th>
                    <td class="r mono">{{ fmt(r.current, r.unit) }}</td><td class="r mono">{{ fmt(r.avg, r.unit) }}</td><td class="r mono">{{ fmt(r.max, r.unit) }}</td>
                    <td class="r mono">{{ r.limit ? fmt(r.limit, r.unit) : '–' }}</td>
                    <td>
                      <Badge v-if="r.pct != null" :tone="r.status === 'critical' ? 'danger' : r.status === 'warning' ? 'warn' : 'ok'">{{ r.pct }} % · {{ t(`util.status.${r.status}`) }}</Badge>
                      <span v-else class="muted">–</span>
                    </td>
                    <td><Sparkline v-if="r.sparkline.filter((x) => x !== null).length > 1" :points="r.sparkline.map((x) => x ?? 0)" :width="96" :height="24" :label="t('util.trend', { label: r.label })" /></td>
                  </tr>
                </tbody>
              </table>
            </div>
            <p v-if="bd.data.value?.truncated" class="muted small">{{ t('util.truncated') }}</p>
          </template>
        </LoadState>
      </Card>
    </template>

    <template v-else>
      <Card :title="t('util.tab.thresholds')">
        <StepIntro :what="t('util.thresholds_what')" :next="t('util.thresholds_next')" />
        <LoadState :loading="schema.loading.value || capacity.loading.value" :error="schema.error.value || capacity.error.value" :ready="fields.length > 0" :lines="6" @retry="schema.reload()">
          <form class="form" @submit.prevent="save">
            <SettingsFieldInput
              v-for="f in fields" :key="f.path" :field="f" :model-value="getPath(draft, f.path)" :disabled="!writable" :error="errors[f.path]"
              @update:model-value="draft = setPath(draft, f.path, $event)"
            />
            <p v-if="failure && !Object.keys(errors).length" class="err" role="alert">{{ failure }}</p>
            <div v-if="writable" class="row">
              <Button type="submit" variant="primary" :busy="saving" :disabled="!hasChanges(changes)">{{ t('settings.save') }}</Button>
              <Button variant="ghost" :disabled="!hasChanges(changes) || saving" @click="draft = JSON.parse(JSON.stringify(original))">{{ t('settings.discard') }}</Button>
            </div>
          </form>
        </LoadState>
      </Card>
    </template>
  </div>
</template>

<style scoped>
.gap { margin-top: var(--sp-4); }
.sel { max-width: 22rem; }
.filters { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); margin-bottom: var(--sp-4); }
.h { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs-l); margin: var(--sp-3) 0 var(--sp-2); }
.top { display: grid; gap: var(--sp-2); margin-bottom: var(--sp-5); }
.top li { display: flex; align-items: center; gap: var(--sp-3); }
.rk { width: 1.5rem; color: var(--text-3); }
.track { flex: 0 0 8rem; height: 8px; border-radius: 999px; background: var(--surface-2); overflow: hidden; }
.fill { display: block; height: 100%; background: var(--accent); border-radius: 999px; }
.fill.lv-warning { background: var(--warn); } .fill.lv-critical { background: var(--danger); }
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; font-size: var(--fs-s); }
.tbl th, .tbl td { padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); text-align: left; white-space: nowrap; }
.tbl thead th { color: var(--text-2); font-weight: 600; }
.tbl tbody th { font-weight: 600; }
.r { text-align: right !important; }
</style>
