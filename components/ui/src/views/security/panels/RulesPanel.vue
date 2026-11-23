<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ListChecks, ArrowUpFromLine } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'
import { stricterModes, tx } from '../util'

/** Rule catalog: the effective mode per scope (ceiling principle) can only be tightened here; loosening is an exception. */
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ layer: '' })
const table = useTable<S['SecurityRule']>((p) => unwrap(api.GET('/security/rules', { params: { query: query(p) } })), { sort: 'id', filters, perPage: 50 })
const columns = computed(() => [
  { key: 'id', label: t('security.rules.rule'), sortable: true },
  { key: 'layer', label: t('security.findings.layer'), hideSmall: true },
  { key: 'kind', label: t('security.rules.kind'), hideSmall: true },
  { key: 'effectiveMode', label: t('security.rules.effective') },
  { key: 'allowedModes', label: t('security.rules.allowed'), hideSmall: true },
  ...(can('security.rules.manage') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])
const tone = (m: string) => (m === 'quarantine' ? 'danger' : m === 'enforce' ? 'ok' : m === 'warn' ? 'warn' : 'neutral') as 'danger' | 'ok' | 'warn' | 'neutral'

const rule = ref<S['SecurityRule'] | null>(null)
const form = reactive({ scopeType: 'server', scopeId: '', mode: '' })
const busy = ref(false)
const error = ref('')
const modes = computed(() => (rule.value ? stricterModes(rule.value.effectiveMode, rule.value.allowedModes) : []))
function openTighten(r: S['SecurityRule']) {
  rule.value = r
  Object.assign(form, { scopeType: r.layer === 'server' ? 'server' : r.layer, scopeId: '', mode: stricterModes(r.effectiveMode, r.allowedModes)[0] ?? '' })
  error.value = ''
}
async function save() {
  if (!rule.value) return
  busy.value = true
  error.value = ''
  try {
    const type = form.scopeType as S['SecurityLayer']
    await unwrap(api.PUT('/security/rules/{ruleId}/mode', { params: { path: { ruleId: rule.value.id } }, body: { scope: { type, id: type === 'server' ? null : form.scopeId }, mode: form.mode as S['RuleMode'] } }))
    push(t('security.rules.saved'))
    rule.value = null
    void table.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('security.tab.rules')" :empty-title="t('security.rules.empty')" :empty-icon="ListChecks" :filtered="!!filters.layer">
    <template #filters>
      <SelectField v-model="filters.layer" :label="t('security.findings.layer')" :options="['server', 'subscription', 'project'].map((v) => ({ value: v, label: t(`security.layer.${v}`) }))" :empty="t('common.all')" />
    </template>
    <template #cell-id="{ row }">
      <div class="stack-s">
        <strong>{{ tx(row.titleKey, {}, false, row.id) }}</strong>
        <span class="small muted">{{ tx(row.descriptionKey, {}, false, '') }}</span>
        <code class="small faint">{{ row.id }}</code>
      </div>
    </template>
    <template #cell-layer="{ row }">{{ t(`security.layer.${row.layer}`) }}</template>
    <template #cell-kind="{ row }">{{ t(`security.rules.kind_${row.kind}`) }}</template>
    <template #cell-effectiveMode="{ row }">
      <div class="stack-s">
        <Badge :tone="tone(row.effectiveMode)">{{ t(`security.mode.${row.effectiveMode}`) }}</Badge>
        <span v-if="row.effectiveFrom" class="small faint">{{ t(`security.rules.from_${row.effectiveFrom}`) }}</span>
        <span v-if="row.activeExceptions" class="small faint">{{ t('security.rules.exceptions', { count: row.activeExceptions }) }}</span>
      </div>
    </template>
    <template #cell-allowedModes="{ row }">{{ row.allowedModes.map((m) => t(`security.mode.${m}`)).join(' · ') }}</template>
    <template #cell-actions="{ row }">
      <Button size="s" :icon="ArrowUpFromLine" :disabled="!stricterModes(row.effectiveMode, row.allowedModes).length" @click="openTighten(row)">{{ t('security.rules.tighten') }}</Button>
    </template>
  </ListView>

  <FormDialog v-if="rule" :title="t('security.rules.tighten_title', { rule: tx(rule.titleKey, {}, false, rule.id) })" :busy="busy" :error="error" :submit-label="t('security.rules.tighten')" @close="rule = null" @submit="save">
    <StepIntro :what="t('security.rules.tighten_what')" :next="t('security.rules.tighten_next')" />
    <SelectField
      v-model="form.scopeType" :label="t('security.rules.scope')" :hint="t('security.rules.scope_hint')" :help="t('security.rules.scope_help')" :example="t('security.rules.scope_example')"
      :options="['server', 'subscription', 'project'].map((v) => ({ value: v, label: t(`security.layer.${v}`) }))"
    />
    <TextField
      v-if="form.scopeType !== 'server'" v-model="form.scopeId" required mono :label="t('security.rules.scope_id')" :hint="t('security.rules.scope_id_hint')"
      :help="t('security.rules.scope_id_help')" :example="t('security.rules.scope_id_example')"
    />
    <SelectField
      v-model="form.mode" :label="t('security.rules.new_mode')" :hint="t('security.rules.new_mode_hint')" :help="t('security.rules.new_mode_help')" :example="t('security.rules.new_mode_example')"
      :options="modes.map((m) => ({ value: m, label: t(`security.mode.${m}`) }))"
    />
  </FormDialog>
</template>
