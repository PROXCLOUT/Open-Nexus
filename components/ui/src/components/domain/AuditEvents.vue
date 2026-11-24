<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ScrollText } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from './ListView.vue'
import SecuritySeverity from './SecuritySeverity.vue'
import Badge from '@/components/ui/Badge.vue'
import Drawer from '@/components/ui/Drawer.vue'
import SelectField from '@/components/ui/SelectField.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Audit events (contracts/audit-events.md): filterable list, details with chain data in a side panel. All values are rendered as text. */
const { t, te } = useI18n()
const filters = ref<Record<string, string>>({ action: '', actorType: '', category: '', severity: '', result: '', layer: '', requestId: '', from: '', to: '' })
const table = useTable<S['AuditEvent']>((p) => unwrap(api.GET('/system/audit', { params: { query: query({ ...p, from: p.from ? new Date(`${p.from}T00:00:00`).toISOString() : undefined, to: p.to ? new Date(`${p.to}T23:59:59`).toISOString() : undefined }) } })), { sort: '-seq', perPage: 50, filters })
const columns = computed(() => [
  { key: 'timestamp', label: t('audit.time'), sortable: true },
  { key: 'severity', label: t('security.findings.severity'), hideSmall: true },
  { key: 'actor', label: t('audit.actor') },
  { key: 'action', label: t('audit.action') },
  { key: 'result', label: t('audit.result') },
  { key: 'resource', label: t('audit.target'), hideSmall: true },
])
const actionText = (a: string) => (te(`audit.actions.${a}`) ? t(`audit.actions.${a}`) : a)
const active = computed(() => Object.values(filters.value).some(Boolean))
const opt = (prefix: string, values: string[]) => values.map((v) => ({ value: v, label: t(`${prefix}.${v}`) }))
const CATEGORIES = ['authentication', 'access_control', 'configuration', 'resource', 'deployment', 'secret', 'backup', 'extension', 'ai', 'support', 'data_export', 'security', 'network', 'system', 'audit']
const selected = ref<S['AuditEvent'] | null>(null)
const metaRows = computed(() => Object.entries(selected.value?.metadata ?? {}).map(([k, v]) => [k, typeof v === 'string' ? v : JSON.stringify(v)] as const))
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(e) => e.event_id" :caption="t('audit.title')" :empty-title="t('audit.empty')" :empty-text="t('audit.empty_hint')" :empty-icon="ScrollText" :row-click="(e) => (selected = e)" :filtered="active">
    <template #filters>
      <TextField v-model="filters.action" :label="t('audit.action')" mono class="flt" :hint="t('audit.action_hint')" :example="t('audit.action_example')" />
      <SelectField v-model="filters.category" :label="t('audit.category')" :options="opt('audit.category', CATEGORIES)" :empty="t('common.all')" />
      <SelectField v-model="filters.severity" :label="t('security.findings.severity')" :options="opt('severity', ['info', 'warning', 'critical'])" :empty="t('common.all')" />
      <FilterChips v-model="filters.result" :label="t('audit.result')" :options="opt('audit.result', ['success', 'failure', 'denied'])" />
      <SelectField v-model="filters.actorType" :label="t('audit.actor_type')" :options="opt('audit.actor_type', ['user', 'automation', 'agent', 'extension', 'support', 'system'])" :empty="t('common.all')" />
      <SelectField v-model="filters.layer" :label="t('security.findings.layer')" :options="opt('security.layer', ['server', 'subscription', 'project'])" :empty="t('common.all')" />
      <TextField v-model="filters.requestId" :label="t('audit.request_id')" mono class="flt" :hint="t('audit.request_hint')" :example="t('audit.request_example')" />
      <TextField v-model="filters.from" type="date" :label="t('audit.from')" class="flt" />
      <TextField v-model="filters.to" type="date" :label="t('audit.to')" class="flt" />
    </template>
    <template #cell-timestamp="{ row }"><button type="button" class="link" @click="selected = row"><time :datetime="row.timestamp" class="nowrap">{{ formatDate(row.timestamp) }}</time></button></template>
    <template #cell-severity="{ row }"><SecuritySeverity :severity="row.severity" /></template>
    <template #cell-actor="{ row }"><div class="stack-s"><span>{{ t(`audit.actor_type.${row.actor.type}`) }}</span><code class="small faint">{{ row.actor.id }}</code></div></template>
    <template #cell-action="{ row }"><div class="stack-s"><span>{{ actionText(row.action) }}</span><code class="small faint">{{ row.action }}</code></div></template>
    <template #cell-result="{ row }"><Badge :tone="row.result === 'success' ? 'ok' : row.result === 'denied' ? 'warn' : 'danger'">{{ t(`audit.result.${row.result}`) }}</Badge></template>
    <template #cell-resource="{ row }"><code v-if="row.resource" class="small">{{ row.resource.type }}:{{ row.resource.id }}</code></template>
  </ListView>

  <Drawer v-if="selected" :title="t('audit.detail')" side="right" @close="selected = null">
    <dl class="facts det">
      <div><dt>{{ 'seq' }}</dt><dd>{{ selected.seq }}</dd></div>
      <div><dt>{{ t('audit.time') }}</dt><dd>{{ formatDate(selected.timestamp) }}</dd></div>
      <div><dt>{{ t('audit.action') }}</dt><dd><code>{{ selected.action }}</code></dd></div>
      <div><dt>{{ t('audit.result') }}</dt><dd>{{ t(`audit.result.${selected.result}`) }}</dd></div>
      <div><dt>{{ t('audit.actor') }}</dt><dd>{{ t(`audit.actor_type.${selected.actor.type}`) }} · <code>{{ selected.actor.id }}</code><template v-if="selected.actor.on_behalf_of"> ({{ t('audit.on_behalf_of') }} <code>{{ selected.actor.on_behalf_of }}</code>)</template></dd></div>
      <div v-if="selected.source?.ip"><dt>{{ 'IP' }}</dt><dd><code>{{ selected.source.ip }}</code></dd></div>
      <div v-if="selected.policy_id"><dt>{{ t('security.finding.rule') }}</dt><dd><code>{{ selected.policy_id }}</code></dd></div>
      <div><dt>{{ t('audit.request_id') }}</dt><dd><code>{{ selected.request_id }}</code></dd></div>
      <div><dt>{{ 'hash' }}</dt><dd><code class="brk">{{ selected.hash }}</code></dd></div>
      <div><dt>{{ 'prev_hash' }}</dt><dd><code class="brk">{{ selected.prev_hash }}</code></dd></div>
      <div v-for="[k, v] in metaRows" :key="k"><dt>{{ k }}</dt><dd><code class="brk">{{ v }}</code></dd></div>
    </dl>
  </Drawer>
</template>

<style scoped>
.flt { width: 9.5rem; }
.link { all: unset; cursor: pointer; color: var(--accent); }
.link:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.det { padding: var(--sp-4); }
.brk { overflow-wrap: anywhere; font-size: var(--fs-xs); }
</style>
