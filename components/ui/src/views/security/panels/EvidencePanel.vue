<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Archive, Download } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatBytes, formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import SecretDialog from '@/components/ui/SecretDialog.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Evidence from quarantines: metadata only. A download needs reauth (automatic) and, as customer content, support access. */
const props = defineProps<{ quarantineId?: string }>()
const { t } = useI18n()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ type: '' })
const table = useTable<S['EvidenceItem']>((p) => unwrap(api.GET('/security/evidence', { params: { query: query({ ...p, quarantineId: props.quarantineId }) } })), { sort: '-createdAt', filters })
const columns = computed(() => [
  { key: 'type', label: t('evidence.type') },
  { key: 'sha256', label: t('evidence.sha256'), hideSmall: true },
  { key: 'sizeBytes', label: t('evidence.size') },
  { key: 'createdAt', label: t('common.created'), sortable: true },
  { key: 'retentionUntil', label: t('evidence.retention'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const link = ref<S['DownloadLink'] | null>(null)
const busy = ref('')
async function download(e: S['EvidenceItem']) {
  busy.value = e.id
  try { link.value = await unwrap(api.POST('/security/evidence/{evidenceId}/download', { params: { path: { evidenceId: e.id } } })) } catch (err) { push(errorMessage(err), 'danger') } finally { busy.value = '' }
}
</script>

<template>
  <StepIntro v-if="!quarantineId" class="intro" :what="t('evidence.what')" :next="t('evidence.next')" />
  <ListView :table="table" :columns="columns" :row-key="(e) => e.id" :caption="t('security.tab.evidence')" :empty-title="t('evidence.empty')" :empty-text="t('evidence.empty_hint')" :empty-icon="Archive" :filtered="!!filters.type">
    <template #filters>
      <SelectField v-model="filters.type" :label="t('evidence.type')" :options="['filesystem_snapshot', 'memory_dump', 'log_extract'].map((v) => ({ value: v, label: t(`evidence.type_${v}`) }))" :empty="t('common.all')" />
    </template>
    <template #cell-type="{ row }">{{ t(`evidence.type_${row.type}`) }}</template>
    <template #cell-sha256="{ row }"><code class="small" :title="row.sha256">{{ row.sha256.slice(0, 16) }}…</code></template>
    <template #cell-sizeBytes="{ row }">{{ formatBytes(row.sizeBytes) }}</template>
    <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
    <template #cell-retentionUntil="{ row }">{{ formatDate(row.retentionUntil, 'short') }}</template>
    <template #cell-actions="{ row }"><Button size="s" :icon="Download" :busy="busy === row.id" @click="download(row)">{{ t('evidence.download') }}</Button></template>
  </ListView>
  <SecretDialog v-if="link" :title="t('evidence.link_title')" :secrets="{ [t('evidence.link')]: link.url, [t('evidence.sha256')]: link.sha256 }" :text="t('evidence.link_text', { until: formatDate(link.expiresAt) })" @close="link = null" />
</template>

<style scoped>
.intro { margin-bottom: var(--sp-4); }
</style>
