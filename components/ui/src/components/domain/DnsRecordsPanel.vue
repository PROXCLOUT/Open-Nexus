<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Lock, Radar, Upload, Download, RefreshCw, Network, GitCompare, History, Layers } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap, useLoad } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { ALL_TYPES, COMMON_TYPES, deleteBody, displayValue, shortName } from '@/utils/dns'
import ListView from '@/components/domain/ListView.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import CopyField from '@/components/ui/CopyField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import DnsRecordDialog from './DnsRecordDialog.vue'
import DnsProtectedGuard from './DnsProtectedGuard.vue'
import DnsCheckDialog from './DnsCheckDialog.vue'
import DnsImportDialog from './DnsImportDialog.vue'
import DnsZoneTemplatesDialog from './DnsZoneTemplatesDialog.vue'
import DnsDriftDialog from './DnsDriftDialog.vue'
import DnsSnapshotsDialog from './DnsSnapshotsDialog.vue'
import { zoneStatusTone } from '@/utils/dnsmanage'
import type { S } from '@/api/types'

/**
 * Records of a DNS zone: table (type, name, value, TTL, protected badge), filter by type, add/edit/delete with type-specific forms,
 * zone template, "Jetzt prüfen", import/export (technical users). Simple view: only A, AAAA, CNAME, MX and TXT, the rest under "Erweitert".
 */
const props = defineProps<{ zoneId: string }>()
const emit = defineEmits<{ changed: [] }>()
const { t, te } = useI18n()
const { can, simple, isOperator } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const manage = computed(() => can('dns.manage'))
const { data: zone, loading, error, reload: reloadZone } = useLoad(() => unwrap(api.GET('/dns/zones/{zoneId}', { params: { path: { zoneId: props.zoneId } } })))

const showAdvanced = ref(!simple.value)
const filters = ref<Record<string, string>>({ type: '' })
const table = useTable<S['DnsRecord']>(async (p) => {
  const res = await unwrap(api.GET('/dns/zones/{zoneId}/records', { params: { path: { zoneId: props.zoneId }, query: query({ page: p.page, perPage: p.perPage, q: p.q, type: p.type }) as never } }))
  return showAdvanced.value ? res : { ...res, items: res.items.filter((r) => COMMON_TYPES.includes(r.type)) }
}, { perPage: 100, filters })

const typeOptions = computed(() => (showAdvanced.value ? ALL_TYPES : COMMON_TYPES).map((v) => ({ value: v, label: v })))
const columns = computed(() => [
  { key: 'type', label: t('dns.col.type') },
  { key: 'name', label: t('dns.col.name') },
  { key: 'value', label: t('dns.col.value') },
  ...(simple.value ? [] : [{ key: 'ttl', label: t('dns.col.ttl'), hideSmall: true }]),
  { key: 'status', label: t('dns.col.status'), hideSmall: true },
  ...(manage.value ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

const editing = ref<S['DnsRecord'] | null>(null)
const adding = ref(false)
const guarding = ref<S['DnsRecord'] | null>(null)
const checking = ref(false)
const importing = ref(false)
const templating = ref(false)
const drifting = ref(false)
const snapshotting = ref(false)
const live = computed(() => zone.value?.providerType === 'cloudflare')

function changed() { void table.reload(); void reloadZone(); emit('changed') }

function removeRecord(r: S['DnsRecord'], acknowledged: boolean) {
  confirmPlan({
    title: t('dns.delete_title', { name: shortName(r.name, zone.value?.domain), type: r.type }),
    request: (confirm) => {
      const body = deleteBody(r, confirm, acknowledged)
      // The guard: a protected record never reaches the confirming call without the acknowledgement.
      if (!body) return Promise.reject(new Error('dns.record_protected'))
      return api.DELETE('/dns/zones/{zoneId}/records/{recordId}', { params: { path: { zoneId: props.zoneId, recordId: r.id } }, body })
    },
    onDone: () => { push(t('dns.deleted')); changed() },
  })
}
function askDelete(r: S['DnsRecord']) {
  if (r.protected) guarding.value = r
  else removeRecord(r, false)
}
function acknowledged() {
  const r = guarding.value
  guarding.value = null
  if (r) removeRecord(r, true)
}

function sync() { void run(() => unwrap(api.POST('/dns/zones/{zoneId}/sync', { params: { path: { zoneId: props.zoneId } } })), t('dns.sync_done'), () => changed()) }

async function exportZone() {
  try {
    const res = await api.GET('/dns/zones/{zoneId}/export', { params: { path: { zoneId: props.zoneId } }, parseAs: 'text' })
    if (res.error !== undefined || !res.response.ok) throw new Error('export')
    const url = URL.createObjectURL(new Blob([res.data as string], { type: 'text/plain' }))
    const a = Object.assign(document.createElement('a'), { href: url, download: `${zone.value?.domain ?? 'zone'}.zone` })
    a.click()
    URL.revokeObjectURL(url)
  } catch (e) { push(e instanceof Error && e.message === 'export' ? t('dns.export_failed') : errorMessage(e), 'danger') }
}

const tone = (s: string) => (s === 'ok' || s === 'external' || s === 'in_sync' ? 'ok' : s === 'failed' || s === 'mismatch' ? 'danger' : 'warn')
const protectedText = (r: S['DnsRecord']) => {
  const k = `dns.protected.${r.protectedReason ?? 'system'}`
  return simple.value && te(`${k}.simple`) ? t(`${k}.simple`) : t(k)
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!zone" @retry="reloadZone">
    <div v-if="zone" class="stack">
      <Card :title="t('dns.zone.title', { domain: zone.domain })">
        <div class="row wrap">
          <Badge :tone="tone(zone.delegation.status)" :icon="Network">{{ simple ? t(`dns.delegation.${zone.delegation.status}.simple`) : t(`dns.delegation.${zone.delegation.status}`) }}</Badge>
          <Badge v-if="!simple" :tone="tone(zone.sync.status)" :icon="RefreshCw">{{ t(`dns.sync.${zone.sync.status}`) }}</Badge>
          <Badge v-if="live && zone.providerStatus" :tone="zoneStatusTone(zone.providerStatus)" :icon="Network">{{ t(`dns.provider.zone_status.${zone.providerStatus}`) }}</Badge>
          <Badge v-if="zone.driftCount" tone="warn" :icon="GitCompare">{{ t('dnsx.drift.count', { n: zone.driftCount }) }}</Badge>
          <span class="muted">{{ t('dns.zone.records', { count: zone.recordCount }) }}</span>
        </div>
        <template v-if="zone.delegation.status !== 'ok' && zone.delegation.status !== 'external' && zone.nameservers.length">
          <p>{{ simple ? t('dns.zone.set_ns.simple') : t('dns.zone.set_ns') }}</p>
          <ul class="plain ns"><li v-for="n in zone.nameservers" :key="n"><CopyField :value="n" :label="t('dns.zone.nameserver')" /></li></ul>
        </template>
      </Card>

      <ListView
        :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('dns.records')" :empty-title="t('dns.empty')" :empty-text="simple ? t('dns.empty_hint.simple') : t('dns.empty_hint')" :filtered="!!filters.type"
        :searchable="!simple"
      >
        <template #filters>
          <SelectField v-model="filters.type" class="flt" :label="t('dns.col.type')" :empty="t('common.all')" :options="typeOptions" />
          <Switch v-if="simple" v-model="showAdvanced" :label="t('dns.advanced')" :hint="t('dns.advanced_hint')" @update:model-value="table.reload()" />
        </template>
        <template v-if="manage" #actions>
          <Button variant="primary" :icon="Plus" @click="adding = true">{{ t('dns.add') }}</Button>
          <Button :icon="Layers" @click="templating = true">{{ t('dnsx.zt.open') }}</Button>
          <Button v-if="live" :icon="GitCompare" @click="drifting = true">{{ t('dnsx.drift.open') }}</Button>
          <Button :icon="Radar" @click="checking = true">{{ t('dns.check.now') }}</Button>
          <template v-if="!simple">
            <Button variant="ghost" :icon="Upload" @click="importing = true">{{ t('dns.import.open') }}</Button>
            <Button variant="ghost" :icon="Download" @click="exportZone">{{ t('dns.export') }}</Button>
            <Button v-if="isOperator" variant="ghost" :icon="RefreshCw" @click="sync">{{ t('dns.sync_now') }}</Button>
            <Button variant="ghost" :icon="History" @click="snapshotting = true">{{ t('dnsx.snap.open') }}</Button>
          </template>
        </template>
        <template v-if="manage" #empty-action><Button variant="primary" :icon="Plus" @click="adding = true">{{ t('dns.add') }}</Button></template>
        <template #cell-type="{ row }"><Badge>{{ row.type }}</Badge></template>
        <template #cell-name="{ row }"><code>{{ shortName(row.name, zone.domain) }}</code></template>
        <template #cell-value="{ row }"><code class="val">{{ displayValue(row) }}</code></template>
        <template #cell-ttl="{ row }">{{ row.ttl }}</template>
        <template #cell-status="{ row }">
          <span class="row wrap">
            <Badge v-if="row.protected" tone="warn" :icon="Lock" :title="protectedText(row)">{{ t('dns.protected_badge') }}</Badge>
            <Badge v-if="row.origin === 'external'" tone="info">{{ t('dns.record.owner.external') }}</Badge>
            <Badge v-else-if="row.origin === 'template'" tone="info" :title="row.templateId ? t('dnsx.rec.template_version', { v: row.templateVersion ?? 1 }) : undefined">{{ t('dns.record.owner.template') }}</Badge>
            <Badge v-if="row.isCustom && row.origin === 'template'" tone="neutral">{{ t('dnsx.rec.custom') }}</Badge>
            <Badge v-if="row.isLocked" tone="warn" :icon="Lock">{{ t('dnsx.rec.locked') }}</Badge>
            <Badge v-if="!row.syncEnabled && row.origin === 'template'" tone="neutral">{{ t('dnsx.rec.excluded') }}</Badge>
            <Badge v-if="row.drift" tone="warn" :icon="GitCompare" :title="t(`dns.record.drift.${row.drift}`)">{{ t(`dns.record.drift.${row.drift}.simple`) }}</Badge>
            <Badge v-if="row.state === 'pending'" tone="info">{{ t('dns.record.state.pending') }}</Badge>
            <Badge v-else-if="row.state === 'failed'" tone="danger">{{ t('dns.record.state.failed') }}</Badge>
            <span v-if="row.protected" class="sr-only">{{ protectedText(row) }}</span>
          </span>
        </template>
        <template #cell-actions="{ row }">
          <div class="row end">
            <Button size="s" variant="ghost" :icon="Pencil" :aria-label="t('dns.edit_named', { name: shortName(row.name, zone.domain), type: row.type })" @click="editing = row">{{ t('common.edit') }}</Button>
            <Button size="s" variant="ghost" :icon="Trash2" :aria-label="t('dns.delete_named', { name: shortName(row.name, zone.domain), type: row.type })" @click="askDelete(row)">{{ t('common.delete') }}</Button>
          </div>
        </template>
      </ListView>
    </div>
  </LoadState>

  <DnsRecordDialog v-if="adding" :zone-id="zoneId" :zone-domain="zone?.domain" :simple="simple" :cloudflare="zone?.providerType === 'cloudflare'" @close="adding = false" @saved="changed" />
  <DnsRecordDialog v-if="editing" :zone-id="zoneId" :zone-domain="zone?.domain" :record="editing" :simple="simple" :cloudflare="zone?.providerType === 'cloudflare'" @close="editing = null" @saved="changed" />
  <DnsProtectedGuard v-if="guarding" :record="guarding" :zone-domain="zone?.domain" :simple="simple" @close="guarding = null" @acknowledged="acknowledged" />
  <DnsCheckDialog v-if="checking" :zone-id="zoneId" :simple="simple" @close="checking = false; reloadZone()" />
  <DnsImportDialog v-if="importing" :zone-id="zoneId" @close="importing = false" @imported="changed" />
  <DnsZoneTemplatesDialog v-if="templating && zone" :zone-id="zoneId" :zone-domain="zone.domain" :simple="simple" @close="templating = false" @changed="changed" />
  <DnsDriftDialog v-if="drifting && zone" :zone-id="zoneId" :zone-domain="zone.domain" :simple="simple" :can-resolve="manage" @close="drifting = false" @changed="changed" />
  <DnsSnapshotsDialog v-if="snapshotting" :zone-id="zoneId" :simple="simple" :can-restore="manage" @close="snapshotting = false" @changed="changed" />
</template>

<style scoped>
.wrap { flex-wrap: wrap; }
.wrap :deep(.badge) { white-space: normal; }
.ns { display: grid; gap: var(--sp-2); }
.val { overflow-wrap: anywhere; }
.flt { min-width: 9rem; }
</style>
