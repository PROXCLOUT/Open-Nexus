<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronRight, ArrowDownToLine, ArrowUpFromLine } from 'lucide-vue-next'
import { formatMetric } from '@/utils/metrics'
import { MON_UNITS, sparkValues, type MonMetric, type MonRow, type SortKey } from '@/utils/monitoring'
import Sparkline from '@/components/ui/Sparkline.vue'

/** One table of monitoring rows: sortable headers, per cell value + share of the server, sparkline of the focus metric, drill-down and detail buttons. */
const props = defineProps<{ rows: MonRow[]; sortKey: SortKey; dir: 'asc' | 'desc'; focus: MonMetric; selectedId?: string | null; dimmed?: boolean; caption: string }>()
const emit = defineEmits<{ sort: [key: SortKey]; open: [row: MonRow]; drill: [row: MonRow] }>()
const { t, locale } = useI18n()

const fmt = (v: number | null | undefined, m: MonMetric) => formatMetric(v, MON_UNITS[m], locale.value)
const cols: Array<{ key: SortKey; label: string; right?: boolean }> = [
  { key: 'name', label: 'sysmon.col.name' }, { key: 'cpu', label: 'sysmon.col.cpu', right: true }, { key: 'memory', label: 'sysmon.col.memory', right: true }, { key: 'disk', label: 'sysmon.col.disk', right: true },
  { key: 'net_in', label: 'sysmon.col.net_in', right: true }, { key: 'net_out', label: 'sysmon.col.net_out', right: true }, { key: 'requests', label: 'sysmon.col.requests', right: true }, { key: 'share', label: 'sysmon.col.share' },
]
const ariaSort = (k: SortKey) => (props.sortKey === k ? (props.dir === 'asc' ? 'ascending' : 'descending') : 'none')
const used = (r: MonRow, m: MonMetric) => r.metrics[m]
const bar = (r: MonRow, m: MonMetric) => Math.min(100, Math.max(0, r.metrics[m]?.pct ?? 0))
const level = (pct: number | null | undefined) => (pct == null ? 'ok' : pct >= 95 ? 'critical' : pct >= 80 ? 'warning' : 'ok')
const share = (r: MonRow) => r.metrics[props.focus]?.pctOfServer ?? null
const shareText = (r: MonRow) => (share(r) == null ? '–' : `${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }).format(share(r)!)} %`)
const shareMax = computed(() => Math.max(1, ...props.rows.map((r) => share(r) ?? 0)))
</script>

<template>
  <div class="scroll">
    <table class="tbl" :class="{ dimmed }">
      <caption class="sr-only">{{ caption }}</caption>
      <thead>
        <tr>
          <th v-for="c in cols" :key="c.key" scope="col" :class="{ r: c.right }" :aria-sort="ariaSort(c.key)">
            <button type="button" class="sortbtn" :class="{ r: c.right }" @click="emit('sort', c.key)">
              {{ t(c.label) }}
              <ArrowUp v-if="sortKey === c.key && dir === 'asc'" :size="13" aria-hidden="true" />
              <ArrowDown v-else-if="sortKey === c.key" :size="13" aria-hidden="true" />
              <ArrowUpDown v-else :size="13" class="faint" aria-hidden="true" />
            </button>
          </th>
          <th scope="col">{{ t('sysmon.col.trend', { metric: t(`sysmon.metric.${focus}`) }) }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="r in rows" :key="r.id" :class="{ sel: selectedId === r.id }" @click="emit('open', r)">
          <th scope="row" class="name">
            <div class="namecell">
              <button type="button" class="link" :aria-label="t('sysmon.open_detail', { name: r.label })" @click.stop="emit('open', r)">{{ r.label }}</button>
              <button v-if="r.drillable" type="button" class="drill" :aria-label="t('sysmon.drill', { name: r.label })" :title="t('sysmon.drill', { name: r.label })" @click.stop="emit('drill', r)"><ChevronRight :size="16" aria-hidden="true" /></button>
            </div>
            <div v-if="r.context.length" class="ctx small muted">{{ r.context.join(' › ') }}</div>
            <div v-if="r.pendingEnvironments" class="ctx small muted">{{ t('sysmon.pending_envs', { count: r.pendingEnvironments }) }}</div>
          </th>
          <td class="r mono">
            <div>{{ fmt(used(r, 'cpu')?.current, 'cpu') }}</div>
            <div v-if="used(r, 'cpu')?.limit" class="sub small muted">{{ t('sysmon.of', { total: fmt(used(r, 'cpu')!.limit, 'cpu') }) }}</div>
          </td>
          <td v-for="m in (['memory', 'disk'] as const)" :key="m" class="r mono">
            <template v-if="used(r, m)">
              <div>{{ fmt(used(r, m)!.current, m) }}<span v-if="used(r, m)!.limit" class="muted"> / {{ fmt(used(r, m)!.limit, m) }}</span></div>
              <div v-if="used(r, m)!.pct != null" class="mini" :class="`lv-${level(used(r, m)!.pct)}`" role="meter" :aria-label="t(`sysmon.metric.${m}`)" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="used(r, m)!.pct!"><i :style="{ width: `${bar(r, m)}%` }" /></div>
            </template>
            <span v-else class="muted">–</span>
          </td>
          <td v-for="m in (['net_in', 'net_out', 'requests'] as const)" :key="m" class="r mono">
            <span v-if="used(r, m)?.current != null">
              <ArrowDownToLine v-if="m === 'net_in'" :size="12" class="dir" aria-hidden="true" /><ArrowUpFromLine v-else-if="m === 'net_out'" :size="12" class="dir" aria-hidden="true" />{{ fmt(used(r, m)!.current, m) }}
            </span>
            <span v-else class="muted" :title="m === 'requests' ? t('sysmon.no_requests') : undefined">–</span>
          </td>
          <td class="sharecell">
            <div class="mono">{{ shareText(r) }}</div>
            <div class="mini share" aria-hidden="true"><i :style="{ width: `${share(r) == null ? 0 : (share(r)! / shareMax) * 100}%` }" /></div>
          </td>
          <td>
            <Sparkline v-if="sparkValues(r, focus).length > 1" :points="sparkValues(r, focus)" :width="96" :height="26" :label="t('sysmon.trend_label', { name: r.label, metric: t(`sysmon.metric.${focus}`) })" />
            <span v-else class="muted">–</span>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.scroll { overflow-x: auto; }
.tbl { width: 100%; border-collapse: collapse; font-size: var(--fs-s); }
.tbl th, .tbl td { padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); text-align: left; vertical-align: middle; white-space: nowrap; }
.tbl thead th { color: var(--text-2); font-weight: 600; padding-block: var(--sp-1); }
.tbl tbody tr { cursor: pointer; }
.tbl tbody tr:hover { background: var(--surface-2); }
.tbl tbody tr.sel { background: var(--surface-2); box-shadow: inset 3px 0 0 var(--accent); }
.tbl.dimmed { opacity: 0.75; }
.r { text-align: right !important; }
.sortbtn { all: unset; display: inline-flex; align-items: center; gap: 4px; min-height: 1.75rem; cursor: pointer; font-weight: 600; color: inherit; }
.sortbtn.r { flex-direction: row-reverse; }
.sortbtn:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: 4px; }
.namecell { display: flex; align-items: center; gap: var(--sp-1); }
.link { all: unset; cursor: pointer; font-weight: 650; color: var(--text); }
.link:hover { text-decoration: underline; }
.link:focus-visible, .drill:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: 4px; }
.drill { all: unset; display: inline-grid; place-items: center; width: 1.75rem; height: 1.75rem; cursor: pointer; color: var(--text-2); border-radius: 6px; }
.drill:hover { background: var(--surface-3); color: var(--text); }
.ctx { max-width: 22rem; overflow: hidden; text-overflow: ellipsis; }
.sub { font-size: var(--fs-xs); }
.mini { height: 4px; margin-top: 3px; border-radius: 999px; background: var(--viz-track); overflow: hidden; min-width: 5rem; }
.mini i { display: block; height: 100%; background: var(--series-1, var(--accent)); border-radius: 999px; }
.mini.lv-warning i { background: var(--warn); } .mini.lv-critical i { background: var(--danger); }
.sharecell { min-width: 6rem; }
.share { background: var(--viz-track); }
.dir { margin-right: 3px; vertical-align: -1px; color: var(--text-2); }
.tbl :deep(.spark) { --series-1: var(--accent); }
</style>
