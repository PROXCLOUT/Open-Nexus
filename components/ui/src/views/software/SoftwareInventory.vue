<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RefreshCw, ShieldAlert, Hourglass, PackageSearch } from 'lucide-vue-next'
import { api, unwrap, query, errorMessage } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Operator inventory: every component with installed versions, availability, security flag and end-of-life status. */
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ kind: '', security: '', eol: '', updatesAvailable: '' })
const table = useTable<S['SoftwareComponent']>((p) => unwrap(api.GET('/system/software', { params: { query: query(p) } })), { sort: 'name', perPage: 25, filters })
const kinds = ['platform', 'runtime', 'extension', 'template', 'database', 'app_package']
const columns = computed(() => [
  { key: 'name', label: t('software.col.name'), sortable: true },
  { key: 'kind', label: t('software.col.kind'), hideSmall: true },
  { key: 'installed', label: t('software.col.installed') },
  { key: 'latest', label: t('software.col.latest') },
  { key: 'eolStatus', label: t('software.col.eol'), sortable: true },
  { key: 'affectedServices', label: t('software.col.affected'), sortable: true, align: 'end' as const, hideSmall: true },
])
const eolTone = { supported: 'ok', eol_soon: 'warn', eol: 'danger' } as const

const checking = ref(false)
async function check() {
  checking.value = true
  try {
    const r = await unwrap(api.POST('/system/software/check'))
    push(t('software.checked', { count: r.newUpdates }))
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { checking.value = false }
}
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('software.inventory.what')" :next="t('software.inventory.next')" />
    <ListView
      :table="table" :columns="columns" :row-key="(c) => c.id" :caption="t('software.inventory.title')" :empty-title="t('software.inventory.empty')" :empty-text="t('software.inventory.empty_hint')" :empty-icon="PackageSearch"
      :filtered="Object.values(filters).some(Boolean)"
    >
      <template #filters>
        <SelectField v-model="filters.kind" :label="t('software.filter.kind')" :empty="t('common.all')" :options="kinds.map((k) => ({ value: k, label: t(`software.kind.${k}`) }))" />
        <SelectField v-model="filters.eol" :label="t('software.filter.eol')" :empty="t('common.all')" :options="[{ value: 'soon', label: t('software.eol.eol_soon') }, { value: 'passed', label: t('software.eol.eol') }]" />
        <SelectField v-model="filters.security" :label="t('software.filter.security')" :empty="t('common.all')" :options="[{ value: 'true', label: t('software.filter.only_security') }]" />
        <SelectField v-model="filters.updatesAvailable" :label="t('software.filter.updates')" :empty="t('common.all')" :options="[{ value: 'true', label: t('software.filter.with_updates') }]" />
      </template>
      <template v-if="can('system.update')" #actions><Button :icon="RefreshCw" :busy="checking" @click="check">{{ t('software.check') }}</Button></template>
      <template #cell-name="{ row }"><strong>{{ row.name }}</strong><Badge v-if="row.security" class="sp" tone="danger" :icon="ShieldAlert">{{ t('software.flag.security') }}</Badge></template>
      <template #cell-kind="{ row }">{{ t(`software.kind.${row.kind}`) }}</template>
      <template #cell-installed="{ row }">
        <span v-for="v in row.installed" :key="v.version" class="ver mono">{{ v.version }} <span class="muted small">×{{ v.targets }}</span></span>
      </template>
      <template #cell-latest="{ row }">
        <template v-if="row.latest"><span class="mono">{{ row.latest.version }}</span> <Badge>{{ t(`software.level.${row.latest.level}`) }}</Badge> <span v-if="row.updatesAvailable" class="small muted">{{ t('software.updates_available', { count: row.updatesAvailable }) }}</span></template>
        <template v-else>–</template>
      </template>
      <template #cell-eolStatus="{ row }">
        <Badge :tone="eolTone[row.eolStatus]" :icon="Hourglass">{{ t(`software.eol.${row.eolStatus}`) }}</Badge>
        <span v-if="row.eolDate" class="small muted sp">{{ formatDate(row.eolDate, 'short') }}</span>
      </template>
      <template #cell-affectedServices="{ row }">{{ row.affectedServices }} <span class="small muted">/ {{ row.affectedProjects }}</span></template>
    </ListView>
  </div>
</template>

<style scoped>
.ver { display: inline-block; margin-right: var(--sp-2); }
.sp { margin-left: var(--sp-2); }
</style>
