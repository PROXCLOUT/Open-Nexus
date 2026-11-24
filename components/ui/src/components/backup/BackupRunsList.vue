<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Activity, ChevronDown, ChevronRight, History } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { formatBytes, formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** "Läufe": history of the backup runs (start, duration, size, files, state); a row expands to the log and the error code. */
const props = defineProps<{ policyId?: string; subscriptionId?: string; environmentId?: string }>()
const emit = defineEmits<{ restore: [backupId: string, targetId: string] }>()
const { t } = useI18n()
const { can } = useAuth()
const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<S['BackupRun']>((p) => unwrap(api.GET('/backup-runs', { params: { query: query({ ...p, policyId: props.policyId, subscriptionId: props.subscriptionId, environmentId: props.environmentId }) } })), { perPage: 10, sort: '-startedAt', filters })
const open = ref<string>('')
const columns = computed(() => [
  { key: 'startedAt', label: t('backuptargets.run_started'), sortable: true },
  { key: 'status', label: t('backuptargets.run_status') },
  { key: 'policyName', label: t('backuptargets.run_policy'), hideSmall: true },
  { key: 'target', label: t('backuptargets.run_target'), hideSmall: true },
  { key: 'durationSeconds', label: t('backuptargets.run_duration'), sortable: true, hideSmall: true },
  { key: 'sizeBytes', label: t('backuptargets.run_size'), sortable: true, align: 'end' as const },
  { key: 'files', label: t('backuptargets.run_files'), align: 'end' as const, hideSmall: true },
  { key: 'actions', label: '', align: 'end' as const },
])
const dur = (s: number | null | undefined) => (s == null ? '–' : s < 90 ? `${Math.round(s)} s` : `${Math.round(s / 60)} min`)
defineExpose({ reload: () => table.reload() })
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('backuptargets.runs')" :empty-title="t('backuptargets.runs_empty')" :empty-text="t('backuptargets.runs_empty_hint')" :empty-icon="Activity" :searchable="false" :filtered="!!filters.status">
    <template #filters>
      <SelectField v-model="filters.status" :label="t('backuptargets.run_status')" :empty="t('common.all')" :options="['running', 'succeeded', 'failed'].map((s) => ({ value: s, label: t(`backuptargets.runstatus_${s}`) }))" />
    </template>
    <template #cell-startedAt="{ row }">
      <button type="button" class="exp" :aria-expanded="open === row.id" @click="open = open === row.id ? '' : row.id">
        <component :is="open === row.id ? ChevronDown : ChevronRight" :size="14" aria-hidden="true" /> {{ formatDate(row.startedAt) }}
      </button>
      <div v-if="open === row.id" class="log">
        <p v-if="row.errorCode" class="err small" role="alert">{{ t('backuptargets.run_error') }}: <code>{{ row.errorCode }}</code></p>
        <pre v-if="row.log?.length" :aria-label="t('backuptargets.run_log')">{{ row.log.join('\n') }}</pre>
        <p v-else class="muted small">{{ t('backuptargets.run_no_log') }}</p>
        <p class="small muted">{{ t('backuptargets.run_total', { size: formatBytes(row.totalBytes) }) }} <Badge>{{ row.trigger === 'manual' ? t('backuptargets.trigger_manual') : t('backuptargets.trigger_schedule') }}</Badge></p>
      </div>
    </template>
    <template #cell-status="{ row }"><Badge :tone="row.status === 'succeeded' ? 'ok' : row.status === 'failed' ? 'danger' : 'info'" dot>{{ t(`backuptargets.runstatus_${row.status}`) }}</Badge></template>
    <template #cell-policyName="{ row }">{{ row.policyName ?? '–' }}</template>
    <template #cell-target="{ row }">{{ row.targetName ?? '–' }}</template>
    <template #cell-durationSeconds="{ row }">{{ dur(row.durationSeconds) }}</template>
    <template #cell-sizeBytes="{ row }">{{ formatBytes(row.sizeBytes) }}</template>
    <template #cell-files="{ row }">{{ row.filesNew ?? '–' }} / {{ row.filesChanged ?? '–' }}</template>
    <template #cell-actions="{ row }">
      <Button v-if="row.backupId && row.status === 'succeeded' && can('backup.manage')" size="s" variant="ghost" :icon="History" @click="emit('restore', row.backupId, row.targetId)">{{ t('backuptargets.restore') }}</Button>
    </template>
  </ListView>
</template>

<style scoped>
.exp { background: none; border: 0; color: inherit; cursor: pointer; display: inline-flex; gap: var(--sp-1); align-items: center; padding: 0; font: inherit; }
.log { margin-top: var(--sp-2); display: grid; gap: var(--sp-2); }
pre { margin: 0; max-height: 14rem; overflow: auto; background: var(--surface-3); padding: var(--sp-2); border-radius: var(--radius); font-size: 0.8rem; white-space: pre-wrap; }
</style>
