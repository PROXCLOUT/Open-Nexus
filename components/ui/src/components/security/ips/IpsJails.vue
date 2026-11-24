<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import DurationField from './DurationField.vue'
import { formatDuration, jailHelp, jailName } from './ipsFormat'
import type { S } from '@/api/types'

/** Jails (Fail2Ban) and scenarios (CrowdSec) in one table; thresholds editable per row. */
type Scenario = S['IpsScenario']
const { t } = useI18n()
const { push } = useToasts()
const table = useTable<Scenario>((p) => unwrap(api.GET('/system/intrusion-prevention/scenarios', { params: { query: query(p) } })), { sort: 'id' })
const columns = computed(() => [
  { key: 'id', label: t('secips.jails.col_name'), sortable: true },
  { key: 'kind', label: t('secips.jails.col_kind'), hideSmall: true },
  { key: 'source', label: t('secips.jails.col_source'), hideSmall: true },
  { key: 'enabled', label: t('secips.jails.col_enabled'), sortable: true },
  { key: 'maxRetry', label: t('secips.jails.col_maxretry'), hideSmall: true },
  { key: 'findTimeSeconds', label: t('secips.jails.col_findtime'), hideSmall: true },
  { key: 'banDurationSeconds', label: t('secips.jails.col_bantime'), hideSmall: true },
  { key: 'triggeredLast24h', label: t('secips.jails.col_triggered') },
  { key: 'actions', label: '', align: 'end' as const },
])

async function toggle(row: Scenario, enabled: boolean) {
  try {
    await unwrap(api.PATCH('/system/intrusion-prevention/scenarios/{scenarioId}', { params: { path: { scenarioId: row.id } }, body: { enabled } }))
    push(t(enabled ? 'secips.jails.enabled_done' : 'secips.jails.disabled_done', { name: jailName(row.id, row.titleKey) }))
  } catch (e) { push(errorMessage(e), 'danger') }
  void table.reload()
}

// --- edit dialog
const editing = ref<Scenario | null>(null)
const maxRetry = ref('')
const findTime = ref<number | null>(null)
const banTime = ref<number | null>(null)
const saving = ref(false)
const error = ref('')
const maxRetryError = computed(() => (maxRetry.value === '' || (/^\d+$/.test(maxRetry.value) && +maxRetry.value >= 1 && +maxRetry.value <= 1000) ? '' : t('secips.jails.maxretry_range')))
const changed = computed(() => {
  const r = editing.value
  if (!r) return {}
  const c: Record<string, number> = {}
  if (maxRetry.value !== '' && !maxRetryError.value && +maxRetry.value !== r.maxRetry) c.maxRetry = +maxRetry.value
  if (findTime.value !== null && findTime.value !== r.findTimeSeconds) c.findTimeSeconds = findTime.value
  if (banTime.value !== null && banTime.value !== r.banDurationSeconds) c.banDurationSeconds = banTime.value
  return c
})
function edit(r: Scenario) {
  editing.value = r
  maxRetry.value = r.maxRetry == null ? '' : String(r.maxRetry)
  findTime.value = r.findTimeSeconds ?? null
  banTime.value = r.banDurationSeconds ?? null
  error.value = ''
}
async function save() {
  const r = editing.value
  if (!r) return
  if (!Object.keys(changed.value).length) { editing.value = null; return }
  saving.value = true
  error.value = ''
  try {
    await unwrap(api.PATCH('/system/intrusion-prevention/scenarios/{scenarioId}', { params: { path: { scenarioId: r.id } }, body: changed.value }))
    push(t('secips.jails.saved'))
    editing.value = null
    void table.reload()
  } catch (e) { error.value = errorMessage(e) } finally { saving.value = false }
}
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('secips.jails.what')" :next="t('secips.jails.next')" />
    <HelpDisclosure :text="t('secips.jails.explain')" />
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secips.jails.caption')" :empty-title="t('secips.jails.empty')" :empty-text="t('secips.jails.empty_hint')" :empty-icon="ShieldCheck">
      <template #cell-id="{ row }">
        <strong>{{ jailName(row.id, row.titleKey) }}</strong>
        <span v-if="jailHelp(row.id)" class="muted small block">{{ jailHelp(row.id) }}</span>
      </template>
      <template #cell-kind="{ row }"><Badge tone="neutral">{{ t(`ips.kind.${row.kind}`) }}</Badge></template>
      <template #cell-source="{ row }">{{ row.source || '–' }}</template>
      <template #cell-enabled="{ row }">
        <Switch :model-value="row.enabled" :label="row.enabled ? t('secips.jails.on') : t('secips.jails.off')" @update:model-value="(v: boolean) => toggle(row, v)" />
      </template>
      <template #cell-maxRetry="{ row }">{{ row.maxRetry ?? '–' }}</template>
      <template #cell-findTimeSeconds="{ row }">{{ row.findTimeSeconds == null ? '–' : formatDuration(row.findTimeSeconds) }}</template>
      <template #cell-banDurationSeconds="{ row }">{{ row.banDurationSeconds == null ? '–' : formatDuration(row.banDurationSeconds) }}</template>
      <template #cell-triggeredLast24h="{ row }">{{ row.triggeredLast24h ?? 0 }}</template>
      <template #cell-actions="{ row }"><Button size="s" :icon="Pencil" @click="edit(row)">{{ t('common.edit') }}</Button></template>
    </ListView>

    <FormDialog v-if="editing" :title="t('secips.jails.edit_title', { name: jailName(editing.id, editing.titleKey) })" :busy="saving" :error="error" novalidate @close="editing = null" @submit="save">
      <p class="muted">{{ t('secips.jails.edit_intro') }}</p>
      <TextField v-model="maxRetry" :label="t('secips.jails.maxretry')" type="number" :min="1" :max="1000" :hint="t('secips.jails.maxretry_hint')" :help="t('secips.jails.maxretry_help')" :example="t('secips.jails.maxretry_example')" :error="maxRetryError" />
      <DurationField v-model="findTime" :label="t('secips.jails.findtime')" :min="10" :max="604800" :hint="t('secips.jails.findtime_hint')" :help="t('secips.jails.findtime_help')" :example="t('secips.jails.findtime_example')" />
      <DurationField v-model="banTime" :label="t('secips.jails.bantime')" :min="60" :max="2592000" :hint="t('secips.jails.bantime_hint')" :help="t('secips.jails.bantime_help')" :example="t('secips.jails.bantime_example')" />
    </FormDialog>
  </div>
</template>

<style scoped>
.block { display: block; }
.small { font-size: var(--fs-sm); }
</style>
