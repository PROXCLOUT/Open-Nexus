<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { History } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import RunDetail from './RunDetail.vue'
import type { S } from '@/api/types'

const props = defineProps<{ automationId: string; runId?: string }>()
const { t } = useI18n()
const router = useRouter()

const table = useTable<S['AutomationRun']>((p) => unwrap(api.GET('/automations/{automationId}/runs', { params: { path: { automationId: props.automationId }, query: query(p) } })), { sort: '-startedAt' })
const columns = computed(() => [
  { key: 'startedAt', label: t('automations.run_time'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'trigger', label: t('automations.trigger'), hideSmall: true },
  { key: 'durationMs', label: t('automations.duration'), hideSmall: true },
])
const open = (id: string) => router.push(`/automations/${props.automationId}/runs/${id}`)
</script>

<template>
  <div class="stack">
    <RunDetail v-if="runId" :key="runId" :automation-id="automationId" :run-id="runId" @retried="table.reload()" />
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('automations.runs')" :empty-title="t('automations.no_runs')" :empty-text="t('automations.no_runs_hint')" :empty-icon="History" :searchable="false">
      <template #cell-startedAt="{ row }"><button type="button" class="linkbtn" @click="open(row.id)">{{ formatDate(row.startedAt) }}</button></template>
      <template #cell-status="{ row }"><StatusBadge kind="run" :value="row.status" /></template>
      <template #cell-trigger="{ row }">{{ t(`automations.trigger_${row.trigger.type}`) }}<span v-if="row.trigger.eventKey" class="small muted"> · {{ row.trigger.eventKey }}</span></template>
      <template #cell-durationMs="{ row }">{{ row.durationMs == null ? '–' : `${row.durationMs} ms` }}</template>
    </ListView>
  </div>
</template>

<style scoped>
.linkbtn { all: unset; cursor: pointer; color: var(--accent); font-weight: 600; }
.linkbtn:hover { text-decoration: underline; }
.linkbtn:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
</style>
