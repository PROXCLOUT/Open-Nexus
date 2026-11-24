<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { SearchCheck, Flame } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import SecuritySeverity from '@/components/domain/SecuritySeverity.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import type { S } from '@/api/types'
import { tx } from '../util'

const { t } = useI18n()
const filters = ref<Record<string, string>>({ layer: '', severity: '', status: 'open' })
const table = useTable<S['SecurityFinding']>((p) => unwrap(api.GET('/security/findings', { params: { query: query(p) } })), { sort: '-severity', filters })
const columns = computed(() => [
  { key: 'severity', label: t('security.findings.severity'), sortable: true },
  { key: 'titleKey', label: t('security.findings.what') },
  { key: 'layer', label: t('security.findings.layer'), hideSmall: true },
  { key: 'status', label: t('common.status') },
  { key: 'dueAt', label: t('security.findings.due'), sortable: true, hideSmall: true },
  { key: 'lastSeenAt', label: t('security.findings.last_seen'), sortable: true, hideSmall: true },
])
const opt = (prefix: string, values: string[]) => values.map((v) => ({ value: v, label: t(`${prefix}.${v}`) }))
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(f) => f.id" :caption="t('security.tab.findings')" :empty-title="t('security.findings.empty')" :empty-text="t('security.findings.empty_hint')" :empty-icon="SearchCheck" :row-to="(f) => `/security/findings/${f.id}`" :filtered="!!filters.layer || !!filters.severity || filters.status !== 'open'">
    <template #filters>
      <FilterChips v-model="filters.status" :label="t('common.status')" :options="opt('security.findings.status', ['open', 'acknowledged', 'resolved'])" />
      <SelectField v-model="filters.layer" :label="t('security.findings.layer')" :options="opt('security.layer', ['server', 'subscription', 'project'])" :empty="t('common.all')" />
      <SelectField v-model="filters.severity" :label="t('security.findings.severity')" :options="opt('severity', ['critical', 'warning', 'info'])" :empty="t('common.all')" />
    </template>
    <template #cell-severity="{ row }"><SecuritySeverity :severity="row.severity" /></template>
    <template #cell-titleKey="{ row }">
      <div class="stack-s">
        <RouterLink :to="`/security/findings/${row.id}`"><strong>{{ tx(row.titleKey, row.params ?? {}, false, row.titleKey) }}</strong></RouterLink>
        <span class="small muted">
          <Badge v-if="row.exploited" tone="danger" :icon="Flame">{{ t('security.findings.exploited') }}</Badge>
          <template v-if="row.occurrences > 1"> {{ t('security.findings.occurrences', { count: row.occurrences }) }}</template>
        </span>
      </div>
    </template>
    <template #cell-layer="{ row }">{{ t(`security.layer.${row.layer}`) }}</template>
    <template #cell-status="{ row }"><StatusBadge kind="finding" :value="row.status" /></template>
    <template #cell-dueAt="{ row }">{{ formatDate(row.dueAt) }}</template>
    <template #cell-lastSeenAt="{ row }">{{ formatDate(row.lastSeenAt) }}</template>
  </ListView>
</template>
