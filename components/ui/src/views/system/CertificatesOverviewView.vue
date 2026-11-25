<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, BadgeCheck, CircleCheck, Hourglass, LayoutGrid, RefreshCw } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useJobAction } from '@/composables/useJobAction'
import { useTable } from '@/composables/useTable'
import { certificateDays, certificateTone, isRenewable } from '@/utils/certificates'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Operator overview: all certificates across subscriptions with status and expiry; renew now where the platform can. Issuing and custom upload stay with the domain. */
const { t, d } = useI18n()
const auth = useAuth()
const { run } = useJobAction()
const filters = ref<Record<string, string>>({ status: '', expiresBefore: '' })
const counts = ref<{ total: number; issued: number; failed: number; expiring: number } | null>(null)
const renewing = ref<string | null>(null)
const manage = computed(() => auth.can('certificate.manage'))

const table = useTable<S['Certificate']>(async (p) => unwrap(api.GET('/certificates', { params: { query: query(p) } })), { sort: 'notAfter', filters })

const columns = computed(() => [
  { key: 'hostname', label: t('certops.col.host'), sortable: true },
  { key: 'issuer', label: t('certops.col.issuer'), hideSmall: true },
  { key: 'status', label: t('certops.col.status'), sortable: true },
  { key: 'notAfter', label: t('certops.col.expires'), sortable: true },
  { key: 'actions', label: '', align: 'end' as const },
])
const statusOptions = computed(() => ['issued', 'pending', 'renewing', 'failed', 'expired'].map((v) => ({ value: v, label: t(`certops.status.${v}`) })))
const expiryOptions = computed(() => [{ value: new Date(Date.now() + 30 * 86_400_000).toISOString(), label: t('certops.filter.expiring') }])

async function total(extra: Record<string, string> = {}): Promise<number> {
  return (await unwrap(api.GET('/certificates', { params: { query: query({ perPage: 1, ...extra }) } }))).total
}
async function loadCounts() {
  try {
    const soon = new Date(Date.now() + 30 * 86_400_000).toISOString()
    const [all, issued, failed, expiring] = await Promise.all([total(), total({ status: 'issued' }), total({ status: 'failed' }), total({ status: 'issued', expiresBefore: soon })])
    counts.value = { total: all, issued, failed, expiring }
  } catch { counts.value = null }
}
onMounted(loadCounts)

async function renew(c: S['Certificate']) {
  renewing.value = c.id
  await run(() => unwrap(api.POST('/certificates/{certificateId}/renew', { params: { path: { certificateId: c.id } } })), t('certops.renewed', { host: c.hostname }), () => { void table.reload(); void loadCounts() })
  renewing.value = null
}
const when = (iso: string | null | undefined) => (iso ? d(new Date(iso), 'short') : '–')
</script>

<template>
  <PageHeader :title="t('certops.title')" :subtitle="t('certops.subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
  </PageHeader>
  <StepIntro :what="t('certops.intro')" :next="t('certops.intro_next')" class="gap" />

  <div v-if="counts" class="tiles">
    <StatTile :label="t('certops.tile.total')" :value="counts.total" :icon="BadgeCheck" />
    <StatTile :label="t('certops.tile.issued')" :value="counts.issued" :icon="CircleCheck" tone="ok" />
    <StatTile :label="t('certops.tile.expiring')" :value="counts.expiring" :icon="Hourglass" :note="t('certops.tile.expiring_note')" :tone="counts.expiring > 0 ? 'warn' : 'ok'" />
    <StatTile :label="t('certops.tile.failed')" :value="counts.failed" :icon="AlertTriangle" :note="t('certops.tile.failed_note')" :tone="counts.failed > 0 ? 'danger' : 'ok'" />
  </div>

  <ListView
    :table="table" :columns="columns" :row-key="(c) => c.id" :caption="t('certops.title')" :empty-title="t('certops.empty')" :empty-text="t('certops.empty_hint')" :empty-icon="BadgeCheck"
    :filtered="!!filters.status || !!filters.expiresBefore"
  >
    <template #filters>
      <SelectField v-model="filters.status" class="flt" :label="t('certops.filter.status')" :empty="t('common.all')" :options="statusOptions" />
      <SelectField v-model="filters.expiresBefore" class="flt" :label="t('certops.filter.expiry')" :empty="t('common.all')" :options="expiryOptions" />
    </template>
    <template #cell-hostname="{ row }">
      <strong>{{ row.hostname }}</strong> <Badge v-if="row.wildcard">{{ t('certops.wildcard') }}</Badge>
      <span v-if="row.lastError" class="small danger block">{{ t('certops.has_error') }}</span>
    </template>
    <template #cell-issuer="{ row }">{{ t(`certops.issuer.${row.issuer}`) }}</template>
    <template #cell-status="{ row }"><Badge :tone="certificateTone(row)" dot>{{ t(`certops.status.${row.status}`) }}</Badge></template>
    <template #cell-notAfter="{ row }">
      {{ when(row.notAfter) }}
      <span v-if="certificateDays(row) !== null" class="small muted block">{{ (certificateDays(row) ?? 0) >= 0 ? t('certops.days', { days: certificateDays(row) ?? 0 }) : t('certops.days_ago', { days: Math.abs(certificateDays(row) ?? 0) }) }}</span>
    </template>
    <template #cell-actions="{ row }">
      <Button v-if="manage && isRenewable(row)" size="s" variant="ghost" :icon="RefreshCw" :disabled="renewing === row.id" @click.stop="renew(row)">{{ t('certops.renew') }}</Button>
      <span v-else-if="manage && row.issuer === 'custom'" class="small muted">{{ t('certops.custom_note') }}</span>
    </template>
  </ListView>
</template>

<style scoped>
.gap { margin-bottom: var(--sp-4); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); gap: var(--sp-3); margin-bottom: var(--sp-4); }
.block { display: block; }
.danger { color: var(--danger); }
</style>
