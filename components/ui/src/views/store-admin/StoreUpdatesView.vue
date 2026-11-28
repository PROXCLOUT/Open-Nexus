<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowUpCircle } from 'lucide-vue-next'
import { api, unwrap } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { pageOf } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import type { S } from '@/api/types'

/** "Store-Updates": every service from a local Store template with a newer published version. The update itself starts on the service (plan, then confirm). */
const { t } = useI18n()
type Row = S['StoreUpdateItem']
const table = useTable<Row>(async (p) => pageOf((await unwrap(api.GET('/system/store/updates'))).items, p, ['name', 'itemName', 'projectName', 'subscriptionName']), { sort: 'itemName' })
const columns = computed(() => [
  { key: 'name', label: t('storeupdate.overview.service'), sortable: true },
  { key: 'itemName', label: t('storeupdate.overview.entry'), sortable: true, hideSmall: true },
  { key: 'projectName', label: t('storeupdate.overview.project'), hideSmall: true },
  { key: 'installedVersion', label: t('storeupdate.overview.installed') },
  { key: 'latestVersion', label: t('storeupdate.overview.latest') },
  { key: 'state', label: t('storeupdate.overview.state') },
  { key: 'actions', label: '', align: 'end' as const },
])
function state(r: Row): { tone: 'ok' | 'warn' | 'danger' | 'info'; text: string } {
  const replacedBy = (r.replacedBy as { name?: string } | null | undefined)?.name
  if (replacedBy) return { tone: 'info', text: t('storeupdate.overview.state_replaced', { name: replacedBy }) }
  if (r.lastFailure) return { tone: 'danger', text: t('storeupdate.overview.state_failed') }
  if (r.blocked === 'stack_changed') return { tone: 'warn', text: t('storeupdate.overview.state_stack') }
  if (r.blocked === 'no_update_script') return { tone: 'warn', text: t('storeupdate.overview.state_script') }
  return { tone: 'ok', text: t('storeupdate.overview.state_ready') }
}
</script>

<template>
  <PageHeader :title="t('storeupdate.overview.title')" :subtitle="t('storeupdate.overview.count', { count: table.total.value })" />
  <StepIntro :what="t('storeupdate.overview.intro')" :next="t('storeupdate.overview.empty_hint')" class="intro" />
  <ListView
    :table="table" :columns="columns" :row-key="(r) => r.serviceId" :caption="t('storeupdate.overview.title')" :empty-title="t('storeupdate.overview.empty')" :empty-text="t('storeupdate.overview.empty_hint')"
    :empty-icon="ArrowUpCircle" :row-to="(r) => `/services/${r.serviceId}`"
  >
    <template #cell-name="{ row }"><RouterLink :to="`/services/${row.serviceId}`"><strong>{{ row.name }}</strong></RouterLink></template>
    <template #cell-installedVersion="{ row }"><span class="mono">{{ row.installedVersion }}</span></template>
    <template #cell-latestVersion="{ row }"><Badge tone="info" :icon="ArrowUpCircle"><span class="mono">{{ row.latestVersion }}</span></Badge></template>
    <template #cell-state="{ row }"><Badge :tone="state(row).tone" dot>{{ state(row).text }}</Badge></template>
    <template #cell-actions="{ row }"><Button size="s" :to="`/services/${row.serviceId}`">{{ t('storeupdate.overview.open_service') }}</Button></template>
  </ListView>
</template>
