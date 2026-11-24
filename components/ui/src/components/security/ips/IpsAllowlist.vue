<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldPlus, Trash2, Lock, OctagonAlert, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import DurationField from './DurationField.vue'
import { trustProblem } from './ipsFormat'
import type { S } from '@/api/types'

/** Trusted addresses (allowlist): these are never banned. Operator and control plane entries cannot be removed (protection against locking yourself out). */
type Entry = S['IpsAllowlistEntry']
const { t } = useI18n()
const { push } = useToasts()
const table = useTable<Entry>((p) => unwrap(api.GET('/system/intrusion-prevention/allowlist', { params: { query: query(p) } })), { sort: '-createdAt' })
const columns = computed(() => [
  { key: 'cidr', label: t('secips.allow.col_cidr') },
  { key: 'note', label: t('secips.allow.col_note') },
  { key: 'source', label: t('secips.allow.col_source'), hideSmall: true },
  { key: 'expiresAt', label: t('secips.allow.col_expires') },
  { key: 'createdBy', label: t('secips.allow.col_by'), hideSmall: true },
  { key: 'actions', label: '', align: 'end' as const },
])

const adding = ref(false)
const cidr = ref('')
const note = ref('')
const expires = ref<number | null>(null)
const busy = ref(false)
const error = ref('')
const problem = computed(() => (cidr.value.trim() ? trustProblem(cidr.value) : null))
const noteError = computed(() => (note.value.trim().length >= 3 ? '' : t('secips.allow.note_required')))
function open() { adding.value = true; cidr.value = ''; note.value = ''; expires.value = null; error.value = '' }
async function add() {
  if (!cidr.value.trim() || problem.value === 'invalid' || problem.value === 'range_too_large' || noteError.value) { error.value = problem.value && problem.value !== 'wide' ? t(`secips.allow.problem_${problem.value}`) : (noteError.value || t('secips.ban.incomplete')); return }
  busy.value = true
  error.value = ''
  try {
    const body: { cidr: string; note: string; expiresAt?: string } = { cidr: cidr.value.trim(), note: note.value.trim() }
    if (expires.value) body.expiresAt = new Date(Date.now() + expires.value * 1000).toISOString()
    await unwrap(api.POST('/system/intrusion-prevention/allowlist', { body }))
    push(t('secips.allow.added', { cidr: cidr.value.trim() }))
    adding.value = false
    void table.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

const removing = ref<Entry | null>(null)
const remove = (e: Entry) => unwrap(api.DELETE('/system/intrusion-prevention/allowlist/{ipsAllowlistId}', { params: { path: { ipsAllowlistId: e.id } } }))
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('secips.allow.what')" :next="t('secips.allow.next')" />
    <HelpDisclosure :text="t('secips.allow.explain')" />
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secips.allow.caption')" :empty-title="t('secips.allow.empty')" :empty-text="t('secips.allow.empty_hint')" :empty-icon="ShieldCheck">
      <template #actions><Button variant="primary" :icon="ShieldPlus" @click="open">{{ t('secips.allow.add') }}</Button></template>
      <template #cell-cidr="{ row }"><code>{{ row.cidr }}</code></template>
      <template #cell-note="{ row }">{{ row.note || '–' }}</template>
      <template #cell-source="{ row }"><Badge :tone="row.removable ? 'neutral' : 'info'" :icon="row.removable ? undefined : Lock">{{ t(`secips.allow.source_${row.source}`) }}</Badge></template>
      <template #cell-expiresAt="{ row }">{{ row.expiresAt ? formatDate(row.expiresAt) : t('secips.allow.never') }}</template>
      <template #cell-createdBy="{ row }">{{ row.createdBy || '–' }}</template>
      <template #cell-actions="{ row }">
        <Button v-if="row.removable" size="s" :icon="Trash2" @click="removing = row">{{ t('secips.allow.remove') }}</Button>
        <span v-else class="muted small"><Lock :size="14" aria-hidden="true" /> {{ t('secips.allow.locked') }}</span>
      </template>
    </ListView>

    <FormDialog v-if="adding" :title="t('secips.allow.add_title')" :submit-label="t('secips.allow.add')" :busy="busy" :error="error" :disabled="problem === 'invalid' || problem === 'range_too_large'" novalidate @close="adding = false" @submit="add">
      <p class="muted">{{ t('secips.allow.add_intro') }}</p>
      <TextField v-model="cidr" :label="t('secips.allow.cidr')" required mono :hint="t('secips.allow.cidr_hint')" :help="t('secips.allow.cidr_help')" :example="t('secips.allow.cidr_example')" :error="problem === 'invalid' || problem === 'range_too_large' ? t(`secips.allow.problem_${problem}`) : ''" />
      <p v-if="problem === 'wide'" class="warn" role="alert"><OctagonAlert :size="16" aria-hidden="true" /> {{ t('secips.allow.problem_wide') }}</p>
      <TextField v-model="note" :label="t('secips.allow.note')" required :error="error && noteError ? noteError : ''" :hint="t('secips.allow.note_hint')" :help="t('secips.allow.note_help')" :example="t('secips.allow.note_example')" />
      <DurationField v-model="expires" :label="t('secips.allow.expires')" :min="3600" :max="315360000" :hint="t('secips.allow.expires_hint')" :help="t('secips.allow.expires_help')" :example="t('secips.allow.expires_example')" />
    </FormDialog>

    <ConfirmDialog v-if="removing" :title="t('secips.allow.remove_title', { cidr: removing.cidr })" :text="t('secips.allow.remove_text')" :confirm-label="t('secips.allow.remove')" danger :action="() => remove(removing as Entry)" @close="removing = null" @done="() => { push(t('secips.allow.removed')); void table.reload() }" />
  </div>
</template>

<style scoped>
.small { font-size: var(--fs-sm); }
.warn { display: flex; gap: var(--sp-2); align-items: flex-start; color: var(--warning, var(--danger)); margin: 0; }
</style>
