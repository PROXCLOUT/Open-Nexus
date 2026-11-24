<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { FlaskConical } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import type { S } from '@/api/types'

/** Restore tests ("Wiederherstellungstest"): a backup only counts as proven after a passed test. */
const props = defineProps<{ policyId?: string; subscriptionId?: string; environmentId?: string }>()
const { t } = useI18n()
const table = useTable<S['RestoreTest']>((p) => unwrap(api.GET('/restore-tests', { params: { query: query({ ...p, policyId: props.policyId, subscriptionId: props.subscriptionId, environmentId: props.environmentId }) } })), { perPage: 10, sort: '-startedAt', filters: ref({}) })
const columns = computed(() => [
  { key: 'startedAt', label: t('backuptargets.run_started'), sortable: true },
  { key: 'result', label: t('backuptargets.test_result') },
  { key: 'trigger', label: t('backuptargets.test_trigger'), hideSmall: true },
  { key: 'checks', label: t('backuptargets.test_checks') },
  { key: 'durationSeconds', label: t('backuptargets.run_duration'), align: 'end' as const, hideSmall: true },
])
const tone = (r: string) => (r === 'passed' ? 'ok' : r === 'failed' ? 'danger' : 'info')
defineExpose({ reload: () => table.reload() })
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('backuptargets.tests')" :empty-title="t('backuptargets.tests_empty')" :empty-text="t('backuptargets.tests_empty_hint')" :empty-icon="FlaskConical" :searchable="false">
    <template #cell-startedAt="{ row }">{{ formatDate(row.startedAt) }}</template>
    <template #cell-result="{ row }"><Badge :tone="tone(row.result)" dot>{{ t(`backuptargets.test_${row.result}`) }}</Badge></template>
    <template #cell-trigger="{ row }">{{ row.trigger === 'manual' ? t('backuptargets.trigger_manual') : t('backuptargets.trigger_schedule') }}</template>
    <template #cell-checks="{ row }"><span class="row"><Badge v-for="c in row.checks ?? []" :key="c.id" :tone="c.ok ? 'ok' : 'danger'">{{ t(`backuptargets.rtcheck_${c.id.replace('.', '_')}`) }}</Badge></span></template>
    <template #cell-durationSeconds="{ row }">{{ row.durationSeconds == null ? '–' : `${Math.round(row.durationSeconds)} s` }}</template>
  </ListView>
</template>
