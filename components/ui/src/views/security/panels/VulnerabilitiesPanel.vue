<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, Flame, RefreshCw, CheckCircle2, Clock } from 'lucide-vue-next'
import { api, unwrap, query, useLoad, errorMessage } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StatTile from '@/components/ui/StatTile.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import VulnerabilityDetail from './VulnerabilityDetail.vue'
import VulnerabilityFeeds from './VulnerabilityFeeds.vue'
import VulnerabilityDigest from './VulnerabilityDigest.vue'
import type { S } from '@/api/types'

/**
 * Vulnerabilities in the person's scope: customers see their own services in plain words, developers and operators CVE, version and fix.
 * Operators additionally see the sources and can load them now; everybody can set a personal digest.
 */
const { t } = useI18n()
const { can, simple } = useAuth()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ status: 'open', severity: '', kev: '', fixAvailable: '' })
const table = useTable<S['Vulnerability']>((p) => unwrap(api.GET('/vulnerabilities', { params: { query: query(p) } })), { sort: '-priority', perPage: 25, filters })
const summary = useLoad(() => unwrap(api.GET('/vulnerabilities/summary')))

const columns = computed(() => [
  { key: 'id', label: t('vuln.col.vulnerability'), sortable: false },
  { key: 'severity', label: t('vuln.col.severity'), sortable: true },
  { key: 'priority', label: t('vuln.col.priority'), sortable: true, hideSmall: true },
  { key: 'affected', label: t('vuln.col.affected'), sortable: true, align: 'end' as const },
  { key: 'fixedVersion', label: t('vuln.col.fixed'), hideSmall: true },
  { key: 'status', label: t('vuln.col.status') },
])
const SEV: Record<string, Tone> = { critical: 'danger', high: 'danger', medium: 'warn', low: 'neutral', none: 'neutral' }
const STATUS: Record<string, Tone> = { open: 'danger', mitigated: 'warn', accepted: 'warn', fixed: 'ok' }
const PRIORITY: Record<string, Tone> = { urgent: 'danger', high: 'warn', normal: 'neutral', low: 'neutral' }

const selected = ref<string>()
const syncing = ref(false)
async function syncNow() {
  syncing.value = true
  try {
    await unwrap(api.POST('/system/vulnerability-feeds/sync', { body: { rematch: true } }))
    push(t('vuln.sync_started'))
    window.setTimeout(() => { void table.reload(); void summary.reload() }, 3000)
  } catch (e) {
    push(errorMessage(e), 'danger')
  } finally {
    syncing.value = false
  }
}
function changed() { void table.reload(); void summary.reload() }
const important = computed(() => (summary.data.value?.counts.critical ?? 0) + (summary.data.value?.counts.high ?? 0))
</script>

<template>
  <div class="root">
    <StepIntro :what="simple ? t('vuln.intro_what.simple') : t('vuln.intro_what')" :next="simple ? t('vuln.intro_next.simple') : t('vuln.intro_next')" />

    <LoadState :loading="summary.loading.value" :error="summary.error.value" :ready="!!summary.data.value" :lines="2" @retry="summary.reload()">
      <template v-if="summary.data.value">
        <p v-if="simple" class="lead" role="status">
          <CheckCircle2 v-if="important === 0" :size="18" aria-hidden="true" class="ok" />
          <ShieldAlert v-else :size="18" aria-hidden="true" class="bad" />
          {{ important === 0 ? t('vulnerability.summary.none.simple') : t('vulnerability.summary.important.simple', { count: important }) }}
        </p>
        <div v-else class="tiles">
          <StatTile :label="t('vulnerability.severity.critical')" :value="summary.data.value.counts.critical ?? 0" :icon="ShieldAlert" :tone="(summary.data.value.counts.critical ?? 0) > 0 ? 'danger' : 'ok'" />
          <StatTile :label="t('vulnerability.severity.high')" :value="summary.data.value.counts.high ?? 0" :tone="(summary.data.value.counts.high ?? 0) > 0 ? 'warn' : 'ok'" />
          <StatTile :label="t('vulnerability.severity.medium')" :value="summary.data.value.counts.medium ?? 0" />
          <StatTile :label="t('vuln.kev_tile')" :value="summary.data.value.kevAffected ?? 0" :icon="Flame" :note="t('vuln.kev_note')" :tone="(summary.data.value.kevAffected ?? 0) > 0 ? 'danger' : 'ok'" />
          <StatTile :label="t('vuln.last_match')" :value="summary.data.value.lastMatchAt ? formatDate(summary.data.value.lastMatchAt) : '–'" :icon="Clock" :note="t('vuln.last_sync', { date: summary.data.value.lastSyncAt ? formatDate(summary.data.value.lastSyncAt) : '–' })" />
        </div>
      </template>
    </LoadState>

    <ListView
      :table="table" :columns="columns" :row-key="(v) => v.id" :caption="t('vuln.title')" :empty-title="filters.status === 'open' ? t('vuln.empty') : t('vuln.empty_filtered')" :empty-text="t('vuln.empty_hint')"
      :empty-icon="CheckCircle2" :filtered="filters.status !== 'open' || !!filters.severity || !!filters.kev || !!filters.fixAvailable"
    >
      <template #filters>
        <SelectField v-model="filters.status" :label="t('vuln.col.status')" :empty="t('common.all')" :options="['open', 'mitigated', 'accepted', 'fixed'].map((v) => ({ value: v, label: t(`vulnerability.status.${v}`) }))" />
        <SelectField v-if="!simple" v-model="filters.severity" :label="t('vuln.col.severity')" :empty="t('common.all')" :options="['critical', 'high', 'medium', 'low'].map((v) => ({ value: v, label: t(`vulnerability.severity.${v}`) }))" />
        <SelectField v-if="!simple" v-model="filters.kev" :label="t('vuln.filter.kev')" :empty="t('common.all')" :options="[{ value: 'true', label: t('vuln.filter.only_kev') }]" />
        <SelectField v-if="!simple" v-model="filters.fixAvailable" :label="t('vuln.filter.fix')" :empty="t('common.all')" :options="[{ value: 'true', label: t('vuln.filter.fix_yes') }, { value: 'false', label: t('vuln.filter.fix_no') }]" />
      </template>
      <template #actions>
        <Button v-if="can('vulnerability.feed.manage')" :icon="RefreshCw" :busy="syncing" @click="syncNow">{{ t('vuln.sync_now') }}</Button>
      </template>
      <template #cell-id="{ row }">
        <button type="button" class="link" @click="selected = row.id"><strong>{{ simple ? t('vuln.simple_name', { count: row.affected.total }) : row.id }}</strong></button>
        <p v-if="!simple" class="small muted nomargin">{{ row.title }}</p>
        <p v-else class="small muted nomargin">{{ t(row.summaryKey?.key ? `${row.summaryKey.key}.simple` : 'vulnerability.summary.minor.simple', { count: row.affected.total }) }}</p>
      </template>
      <template #cell-severity="{ row }">
        <span class="flags">
          <Badge :tone="SEV[row.severity]" :icon="ShieldAlert">{{ t(`vulnerability.severity.${row.severity}`) }}</Badge>
          <Badge v-if="row.kev" tone="danger" :icon="Flame">{{ t('vulnerability.kev') }}</Badge>
        </span>
      </template>
      <template #cell-priority="{ row }"><Badge :tone="PRIORITY[row.priority ?? 'normal']">{{ t(`vulnerability.priority.${row.priority ?? 'normal'}`) }}</Badge></template>
      <template #cell-affected="{ row }">{{ row.affected.total }}</template>
      <template #cell-fixedVersion="{ row }"><code v-if="row.fixedVersion">{{ row.fixedVersion }}</code><template v-else>–</template></template>
      <template #cell-status="{ row }"><Badge :tone="STATUS[row.status]">{{ t(`vulnerability.status.${row.status}`) }}</Badge></template>
    </ListView>

    <VulnerabilityFeeds v-if="can('vulnerability.feed.read')" @changed="changed" />
    <VulnerabilityDigest />

    <VulnerabilityDetail v-if="selected" :id="selected" @close="selected = undefined" @changed="changed" />
  </div>
</template>

<style scoped>
.root { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--sp-4); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: var(--sp-3); }
.lead { display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs-l, 1.1rem); margin: 0; }
.ok { color: var(--ok); }
.bad { color: var(--danger); }
.link { all: unset; cursor: pointer; color: var(--accent); text-decoration: underline; text-underline-offset: 2px; }
.link:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: var(--radius-s); }
.nomargin { margin: 0; }
.flags { display: flex; gap: var(--sp-1); flex-wrap: wrap; }
</style>
