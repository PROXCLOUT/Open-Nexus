<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, Plus, Power, PowerOff, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import WafExclusionDialog from './WafExclusionDialog.vue'
import { MIN_REASON, expiryIso, expiryProblem, reasonOk } from './wafUtils'
import type { S } from '@/api/types'

/** Exclusions of one website: list (active / expired / disabled), create, change reason and expiry, switch off, remove. Removing restores the rule at once. */
type Ex = S['WafExclusion']
const props = defineProps<{ domainId: string }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const manage = computed(() => can('waf.manage'))

const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<Ex>((p) => unwrap(api.GET('/sites/{domainId}/waf/exclusions', { params: { path: { domainId: props.domainId }, query: { page: p.page, perPage: p.perPage, q: p.q, status: (p.status as Ex['status']) || undefined } } })), { filters, perPage: 10 })
const statusOptions = computed(() => (['active', 'expired', 'disabled'] as const).map((s) => ({ value: s, label: t(`secwaf.exstatus.${s}`) })))
const columns = computed(() => [
  { key: 'rule', label: t('secwaf.col.rule') },
  { key: 'target', label: t('secwaf.col.scope'), hideSmall: true },
  { key: 'reason', label: t('secwaf.col.reason'), hideSmall: true },
  { key: 'expiresAt', label: t('secwaf.col.expires') },
  { key: 'status', label: t('secwaf.col.status') },
  ...(manage.value ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])
const tone = (s: string) => (s === 'active' ? 'ok' : 'neutral')
const ruleText = (e: Ex) => (e.ruleId ? String(e.ruleId) : e.ruleIdRange ? `${e.ruleIdRange.from}–${e.ruleIdRange.to}` : e.ruleTag ?? '–')
const targetText = (e: Ex) => {
  const tg = e.target
  if (!tg || (!tg.pathPrefix && !tg.variable)) return t('secwaf.exscope.all')
  return [tg.pathPrefix, tg.variable ? `${tg.variable}${tg.name ? `:${tg.name}` : ''}` : ''].filter(Boolean).join(' · ')
}
function changed() { void table.reload(); emit('changed') }

const adding = ref(false)
const editing = ref<Ex | null>(null)
const removing = ref<Ex | null>(null)
const reason = ref('')
const expires = ref('')
const editBusy = ref(false)
const editError = ref('')
function edit(e: Ex) { editing.value = e; reason.value = e.reason; expires.value = e.expiresAt.slice(0, 10); editError.value = '' }
const editProblem = computed(() => (!reasonOk(reason.value) ? t('secwaf.ex.err.reason', { min: MIN_REASON }) : expiryProblem(expires.value, 90) === 'empty' ? t('secwaf.ex.err.empty') : ''))
async function saveEdit() {
  const e = editing.value
  if (!e || editProblem.value) { editError.value = editProblem.value; return }
  editBusy.value = true
  editError.value = ''
  try {
    await unwrap(api.PATCH('/sites/{domainId}/waf/exclusions/{exclusionId}', { params: { path: { domainId: props.domainId, exclusionId: e.id } }, body: { reason: reason.value.trim(), expiresAt: expiryIso(expires.value) } }))
    push(t('secwaf.ex.updated'))
    editing.value = null
    changed()
  } catch (err) { editError.value = errorMessage(err) } finally { editBusy.value = false }
}
async function toggle(e: Ex) {
  try {
    await unwrap(api.PATCH('/sites/{domainId}/waf/exclusions/{exclusionId}', { params: { path: { domainId: props.domainId, exclusionId: e.id } }, body: { enabled: e.status === 'disabled' } }))
    push(t(e.status === 'disabled' ? 'secwaf.ex.enabled' : 'secwaf.ex.disabled'))
    changed()
  } catch (err) { push(errorMessage(err), 'danger') }
}
const doRemove = () => unwrap(api.DELETE('/sites/{domainId}/waf/exclusions/{exclusionId}', { params: { path: { domainId: props.domainId, exclusionId: removing.value?.id ?? '' } } })).then(() => { push(t('secwaf.ex.removed')); changed() })
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('secwaf.ex.list_intro') }}</p>
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secwaf.ex.list_title')" :empty-title="t('secwaf.ex.empty')" :empty-text="t('secwaf.ex.empty_hint')" :filtered="!!filters.status" :searchable="false">
      <template #filters><FilterChips v-model="filters.status" :options="statusOptions" :label="t('secwaf.col.status')" /></template>
      <template v-if="manage" #actions><Button variant="primary" :icon="Plus" @click="adding = true">{{ t('secwaf.ex.new') }}</Button></template>
      <template #cell-rule="{ row }"><code>{{ ruleText(row) }}</code></template>
      <template #cell-target="{ row }">{{ targetText(row) }}</template>
      <template #cell-reason="{ row }"><span class="reason">{{ row.reason }}</span></template>
      <template #cell-expiresAt="{ row }">{{ formatDate(row.expiresAt, 'short') }}</template>
      <template #cell-status="{ row }"><Badge :tone="tone(row.status)">{{ t(`secwaf.exstatus.${row.status}`) }}</Badge></template>
      <template #cell-actions="{ row }">
        <div class="row end">
          <Button size="s" variant="ghost" :icon="Pencil" @click="edit(row)">{{ t('common.edit') }}</Button>
          <Button v-if="row.status !== 'expired'" size="s" variant="ghost" :icon="row.status === 'disabled' ? Power : PowerOff" @click="toggle(row)">{{ row.status === 'disabled' ? t('secwaf.ex.enable') : t('secwaf.ex.disable') }}</Button>
          <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
        </div>
      </template>
    </ListView>

    <WafExclusionDialog v-if="adding" :domain-id="domainId" @close="adding = false" @saved="changed" />
    <FormDialog v-if="editing" :title="t('secwaf.ex.edit_title')" novalidate :busy="editBusy" :error="editError" @close="editing = null" @submit="saveEdit">
      <TextField v-model="reason" multiline :rows="3" :label="t('secwaf.ex.reason')" :hint="t('secwaf.ex.reason_counter', { count: reason.trim().length, min: MIN_REASON })" :help="t('secwaf.ex.reason_help')" required />
      <TextField v-model="expires" type="date" :label="t('secwaf.ex.expires')" :hint="t('secwaf.ex.edit_expires_hint')" required />
    </FormDialog>
    <ConfirmDialog v-if="removing" :title="t('secwaf.ex.remove_title')" :text="t('secwaf.ex.remove_text', { rule: ruleText(removing) })" :confirm-label="t('common.remove')" danger :action="doRemove" @close="removing = null" />
  </div>
</template>

<style scoped>
.reason { display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; max-width: 28rem; }
</style>
