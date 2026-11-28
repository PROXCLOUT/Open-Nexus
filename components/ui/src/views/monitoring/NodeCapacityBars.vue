<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { CircleAlert, CircleCheck, TriangleAlert } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import type { S } from '@/api/types'
import LoadState from '@/components/domain/LoadState.vue'

type Res = S['NodeCapacityResource']
/**
 * Capacity of one node per resource on the scale total x overcommit: [system | allocated | free] with a marker for what is really used
 * (allocated vs allocatable vs used). Status is text + icon, never colour alone.
 */
const props = defineProps<{ nodeId: string; name: string }>()
const { t, locale } = useI18n()
const cap = useLoad(() => unwrap(api.GET('/system/nodes/{nodeId}/capacity', { params: { path: { nodeId: props.nodeId } } })))

const nf = (n: number, d = 1) => new Intl.NumberFormat(locale.value, { maximumFractionDigits: d }).format(n)
function fmt(v: number, unit: Res['unit']): string {
  if (unit === 'MB') return `${nf(v / 1024)} GB`
  return unit === 'cores' ? `${nf(v)} ${t('cc.cap.cores')}` : `${nf(v, 0)} GB`
}
function seg(res: Res) {
  const scale = res.total * res.overcommitRatio
  const sys = (res.systemReserved / scale) * 100
  const alloc = (Math.min(res.allocated, res.allocatable) / scale) * 100
  const free = Math.max(0, 100 - sys - alloc)
  const used = res.used == null ? null : Math.min(100, (res.used / scale) * 100)
  const pct = res.allocatable > 0 ? Math.round((res.allocated / res.allocatable) * 100) : 0
  return { sys, alloc, free, used, pct }
}
const icon = (s: string) => (s === 'critical' ? CircleAlert : s === 'warning' ? TriangleAlert : CircleCheck)
</script>

<template>
  <LoadState :loading="cap.loading.value" :error="cap.error.value" :ready="!!cap.data.value" :lines="3" @retry="cap.reload()">
    <section class="node" :aria-label="name">
      <h3>{{ name }}</h3>
      <div v-for="res in cap.data.value?.resources.filter((r) => !r.resource.startsWith('build_'))" :key="res.resource" class="res">
        <div class="rh">
          <span>{{ t(`cc.cap.res.${res.resource}`) }}</span>
          <span class="status" :class="res.status"><component :is="icon(res.status)" :size="13" aria-hidden="true" /> {{ seg(res).pct }} % · {{ t(`cc.cap.status.${res.status}`) }}</span>
        </div>
        <div class="bar" role="meter" :aria-label="`${name} ${t(`cc.cap.res.${res.resource}`)}`" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="seg(res).pct" :aria-valuetext="`${seg(res).pct} %`">
          <i class="sys" :style="{ width: `${seg(res).sys}%` }" />
          <i class="alloc" :class="res.status" :style="{ width: `${seg(res).alloc}%` }" />
          <i class="free" :style="{ width: `${seg(res).free}%` }" />
          <b v-if="seg(res).used !== null" class="mark" :style="{ left: `${seg(res).used}%` }" />
        </div>
        <div class="nums mono">
          <span>{{ t('cc.cap.allocated') }} {{ fmt(res.allocated, res.unit) }}</span>
          <span>{{ t('sysmon.allocatable') }} {{ fmt(res.allocatable, res.unit) }}</span>
          <span>{{ t('cc.cap.used') }} {{ res.used == null ? '–' : fmt(res.used, res.unit) }}</span>
          <span class="muted">{{ t('cc.cap.total') }} {{ fmt(res.total, res.unit) }}<template v-if="res.overcommitRatio > 1"> × {{ res.overcommitRatio }}</template></span>
        </div>
      </div>
    </section>
  </LoadState>
</template>

<style scoped>
.node { padding: var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); box-shadow: var(--hl), var(--shadow-1); min-width: 0; }
.node h3 { margin: 0 0 var(--sp-3); font-size: var(--fs); }
.res { margin-bottom: var(--sp-3); }
.rh { display: flex; justify-content: space-between; gap: var(--sp-2); font-size: var(--fs-s); margin-bottom: 6px; }
.status { display: inline-flex; align-items: center; gap: 4px; font-weight: 650; }
.status.warning { color: var(--warn); } .status.critical { color: var(--danger); }
.bar { position: relative; display: flex; height: 14px; border-radius: 4px; overflow: hidden; background: var(--viz-track); gap: 2px; }
.bar i { display: block; height: 100%; }
.sys { background: repeating-linear-gradient(45deg, var(--surface-3), var(--surface-3) 3px, var(--border-strong) 3px, var(--border-strong) 4px); }
.alloc { background: var(--series-1, var(--accent)); }
.bar i.alloc.warning { background: var(--viz-warn); } .bar i.alloc.critical { background: var(--viz-danger); }
.free { background: var(--viz-track); }
.bar .mark { position: absolute; top: -2px; bottom: -2px; width: 3px; margin-left: -1.5px; background: var(--text); border-radius: 2px; box-shadow: 0 0 0 2px var(--surface); }
.nums { display: flex; flex-wrap: wrap; gap: 2px var(--sp-3); margin-top: 6px; font-size: var(--fs-xs); }
</style>
