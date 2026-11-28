<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download, Radio, Table2, Trash2, X, ChevronRight, Info } from 'lucide-vue-next'
import { api, unwrap, query, errorMessage } from '@/composables/useApi'
import { RANGES, type RangeId } from '@/utils/metrics'
import {
  MON_METRICS, downloadText, filterRows, levelOfPath, sortRows, toCsv, type Crumb, type MonLevel, type MonMetric, type MonRow, type SortKey,
} from '@/utils/monitoring'
import type { S } from '@/api/types'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadState from '@/components/domain/LoadState.vue'
import UtilizationPanel from '@/components/domain/UtilizationPanel.vue'
import MonitoringTable from './MonitoringTable.vue'

/**
 * Utilisation by customer → subscription → project → environment → service: one level at a time, drill-down by path, sort, filter, "Top 10",
 * live refresh every 5 s, CSV export, detail graphs of a row. Everything in deletion is listed apart and not counted.
 */
const { t } = useI18n()

const path = ref<Crumb[]>([])
const level = computed<MonLevel>(() => levelOfPath(path.value))
const range = ref<RangeId>('24h')
const sortKey = ref<SortKey>('cpu')
const dir = ref<'asc' | 'desc'>('desc')
const focus = ref<MonMetric>('cpu')
const top10 = ref(false)
const filter = ref('')
const live = ref(false)
const showPending = ref(false)

const data = ref<S['MonitoringBreakdown']>()
const loading = ref(true)
const error = ref('')
let generation = 0

async function load(silent = false) {
  const run = ++generation
  if (!silent) loading.value = true
  try {
    const res = await unwrap(api.GET('/metrics/monitoring', {
      params: { query: query({ level: level.value, parentId: path.value.at(-1)?.id, range: range.value, sort: focus.value, top: top10.value ? 10 : undefined }) },
    }))
    if (run !== generation) return
    data.value = res
    error.value = ''
  } catch (e) {
    if (run === generation) error.value = errorMessage(e)
  } finally {
    if (run === generation) loading.value = false
  }
}
watch([level, () => path.value.at(-1)?.id, range, focus, top10], () => void load(), { immediate: true })

// Live mode: refresh every 5 s while the tab is visible (the server graphs below use the SSE stream of /metrics/live)
let timer: ReturnType<typeof setInterval> | undefined
watch(live, (on) => {
  clearInterval(timer)
  timer = on ? setInterval(() => { if (document.visibilityState !== 'hidden') void load(true) }, 5000) : undefined
})
onBeforeUnmount(() => { generation++; clearInterval(timer) })

const rows = computed(() => sortRows(filterRows(data.value?.items ?? [], filter.value), sortKey.value, dir.value, focus.value))
const pending = computed(() => sortRows(filterRows(data.value?.pendingItems ?? [], filter.value), sortKey.value, dir.value, focus.value))

function sortBy(key: SortKey) {
  if (sortKey.value === key) dir.value = dir.value === 'asc' ? 'desc' : 'asc'
  else { sortKey.value = key; dir.value = key === 'name' ? 'asc' : 'desc' }
  if (key !== 'name' && key !== 'share') focus.value = key
}
function drill(r: MonRow) {
  path.value = [...path.value, { level: r.level, id: r.id, label: r.label }]
  detail.value = null
  filter.value = ''
}
function goto(index: number) { path.value = path.value.slice(0, index); detail.value = null; filter.value = '' }

// Detail graphs of one row. Customers have no series of their own: the sum of their subscriptions is drawn.
const detail = ref<MonRow | null>(null)
const detailIds = ref<string[]>([])
const detailScope = computed(() => (detail.value?.level === 'customer' ? 'subscription' : detail.value?.level ?? 'service'))
async function open(r: MonRow) {
  detail.value = r
  detailIds.value = []
  if (r.level !== 'customer') { detailIds.value = [r.id]; return }
  try {
    const subs = await unwrap(api.GET('/metrics/monitoring', { params: { query: query({ level: 'subscription', parentId: r.id, range: '1h' }) } }))
    if (detail.value?.id === r.id) detailIds.value = [...subs.items, ...subs.pendingItems].map((s) => s.id)
  } catch { /* the detail simply stays empty */ }
}

const levelLabel = (l: MonLevel) => t(`sysmon.level.${l}`)
const exportCsv = () => downloadText(`monitoring-${level.value}-${range.value}.csv`, toCsv([...rows.value, ...pending.value]))
const server = computed(() => data.value?.server.metrics)
const hasData = computed(() => (data.value?.items.length ?? 0) + (data.value?.pendingItems.length ?? 0) > 0)
</script>

<template>
  <div class="stack">
    <Card>
      <nav class="path" :aria-label="t('sysmon.path')">
        <ol class="plain crumbs">
          <li>
            <button type="button" class="crumb" :aria-current="path.length === 0 ? 'page' : undefined" @click="goto(0)">{{ t('sysmon.all_customers') }}</button>
          </li>
          <li v-for="(c, i) in path" :key="c.id">
            <ChevronRight :size="14" class="sep" aria-hidden="true" />
            <button type="button" class="crumb" :aria-current="i === path.length - 1 ? 'page' : undefined" :title="levelLabel(c.level)" @click="goto(i + 1)">{{ c.label }}</button>
          </li>
        </ol>
        <span class="lvl small muted">{{ t('sysmon.showing', { level: levelLabel(level) }) }}</span>
      </nav>

      <div class="controls">
        <SelectField v-model="range" :label="t('util.range')" :hint="t('sysmon.range_hint')" :options="RANGES.map((r) => ({ value: r, label: t(`util.range_long_${r}`) }))" />
        <SelectField v-model="focus" :label="t('sysmon.focus')" :hint="t('sysmon.focus_hint')" :options="MON_METRICS.map((m) => ({ value: m, label: t(`sysmon.metric.${m}`) }))" @update:model-value="sortKey = $event as MonMetric" />
        <TextField v-model="filter" :label="t('sysmon.filter')" :hint="t('sysmon.filter_hint')" :placeholder="t('sysmon.filter_placeholder')" type="search" />
        <div class="toggles">
          <Switch v-model="top10" :label="t('sysmon.top10')" :hint="t('sysmon.top10_hint', { metric: t(`sysmon.metric.${focus}`) })" />
          <Switch v-model="live" :label="t('sysmon.live')" :hint="t('sysmon.live_hint')" />
        </div>
      </div>
      <div class="actions">
        <span v-if="live" class="mode small"><Radio :size="14" aria-hidden="true" /> {{ t('sysmon.live_on') }}</span>
        <Button variant="ghost" :disabled="!hasData" @click="exportCsv"><Download :size="16" aria-hidden="true" /> {{ t('sysmon.export') }}</Button>
      </div>

      <dl v-if="server && (server.cpu?.current != null || server.memory?.current != null)" class="srv small">
        <div v-for="m in (['cpu', 'memory', 'disk'] as const)" :key="m"><dt class="muted">{{ t('sysmon.server_total', { metric: t(`sysmon.metric.${m}`) }) }}</dt><dd class="mono">{{ server[m]?.current == null ? '–' : (m === 'cpu' ? `${Math.round(server[m]!.current!)} %` : `${(server[m]!.current! / 1073741824).toFixed(1)} GB`) }}<span v-if="server[m]?.limit" class="muted"> / {{ m === 'cpu' ? `${Math.round(server[m]!.limit!)} %` : `${(server[m]!.limit! / 1073741824).toFixed(0)} GB` }}</span></dd></div>
      </dl>
    </Card>

    <LoadState :loading="loading && !data" :error="error && !data ? error : ''" :ready="!!data" :lines="6" @retry="load()">
      <p v-if="error && data" class="err small" role="alert">{{ error }}</p>
      <Card :title="t('sysmon.table_title', { level: levelLabel(level) })">
        <EmptyState v-if="!hasData" :icon="Table2" :title="t('sysmon.empty')" :text="t('sysmon.empty_hint')" />
        <template v-else>
          <p v-if="!rows.length && filter" class="muted">{{ t('sysmon.no_match') }}</p>
          <MonitoringTable
            v-else :rows="rows" :sort-key="sortKey" :dir="dir" :focus="focus" :selected-id="detail?.id" :caption="t('sysmon.table_title', { level: levelLabel(level) })"
            @sort="sortBy" @open="open" @drill="drill"
          />
          <p v-if="data?.truncated" class="muted small">{{ t('sysmon.truncated') }}</p>
          <p class="note small muted"><Info :size="14" aria-hidden="true" /> {{ t('sysmon.disk_note') }}</p>
        </template>
      </Card>

      <Card v-if="detail" :title="t('sysmon.detail_title', { name: detail.label })" class="detail">
        <template #actions><Button variant="ghost" :aria-label="t('common.close')" @click="detail = null"><X :size="16" aria-hidden="true" /></Button></template>
        <p class="muted small">{{ detail.context.concat(levelLabel(detail.level)).join(' › ') }}<template v-if="detail.pendingDeletion"> · {{ t('sysmon.pending_row') }}</template></p>
        <UtilizationPanel v-if="detailIds.length" :key="detail.id" :scope="detailScope" :ids="detailIds" :request-ids="detail.level === 'service' && detail.metrics.requests ? [detail.id] : []" :height="240" />
        <p v-else class="muted">{{ t('util.no_data') }}</p>
      </Card>

      <Card v-if="data?.pendingItems.length">
        <button type="button" class="toggle" :aria-expanded="showPending" @click="showPending = !showPending"><Trash2 :size="16" aria-hidden="true" /> {{ t('sysmon.pending_title', { count: data.pendingItems.length }) }}</button>
        <p class="muted small">{{ t('sysmon.pending_hint') }}</p>
        <MonitoringTable
          v-if="showPending" dimmed :rows="pending" :sort-key="sortKey" :dir="dir" :focus="focus" :selected-id="detail?.id" :caption="t('sysmon.pending_title', { count: pending.length })"
          @sort="sortBy" @open="open" @drill="drill"
        />
      </Card>
    </LoadState>
  </div>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); }
.path { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: var(--sp-2); margin-bottom: var(--sp-3); }
.crumbs { display: flex; flex-wrap: wrap; align-items: center; gap: 2px; }
.crumbs li { display: inline-flex; align-items: center; }
.sep { color: var(--text-3); }
.crumb { all: unset; cursor: pointer; padding: 0.2rem 0.5rem; border-radius: 6px; font-weight: 600; }
.crumb:hover { background: var(--surface-2); }
.crumb[aria-current="page"] { background: var(--surface-2); }
.crumb:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.controls { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); align-items: start; }
.toggles { display: grid; gap: var(--sp-1); }
.actions { display: flex; justify-content: flex-end; align-items: center; gap: var(--sp-3); margin-top: var(--sp-2); }
.mode { display: inline-flex; align-items: center; gap: var(--sp-1); color: var(--ok); font-weight: 600; }
.srv { display: flex; flex-wrap: wrap; gap: var(--sp-5); margin: var(--sp-3) 0 0; padding-top: var(--sp-3); border-top: 1px solid var(--border); }
.srv dd { margin: 0; font-weight: 650; }
.note { display: flex; align-items: flex-start; gap: var(--sp-2); margin: var(--sp-3) 0 0; }
.toggle { all: unset; display: inline-flex; align-items: center; gap: var(--sp-2); cursor: pointer; font-weight: 650; }
.toggle:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: 4px; }
</style>
