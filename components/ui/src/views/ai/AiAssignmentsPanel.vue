<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Sparkles } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatCount } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Operator: which models a customer (or one of its subscriptions) may use, default model, quota and purposes. */
const props = defineProps<{ customerId: string }>()
const { t } = useI18n()
const { push } = useToasts()

type Assignment = S['AiAssignment']
const table = useTable<Assignment>((p) => unwrap(api.GET('/customers/{customerId}/ai-assignments', { params: { path: { customerId: props.customerId }, query: query(p) } })))
const columns = computed(() => [
  { key: 'models', label: t('ai.assign.models') },
  { key: 'defaultModelId', label: t('ai.assign.default'), hideSmall: true },
  { key: 'quota', label: t('ai.assign.quota'), hideSmall: true },
  { key: 'purposes', label: t('ai.assign.purposes'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

const models = ref<S['AiModel'][]>([])
const subs = ref<Option[]>([])
onMounted(async () => {
  try {
    models.value = (await unwrap(api.GET('/system/ai/models', { params: { query: query({ perPage: 100 }) } }))).items.filter((m) => m.enabled)
    subs.value = (await unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, customerId: props.customerId }) } }))).items.map((s) => ({ value: s.id, label: s.name }))
  } catch { /* the form stays usable with an empty model list; the error shows on save */ }
})

const purposesAll: S['AiPurpose'][] = ['assistant', 'automations', 'api']
const editing = ref<Assignment | 'new' | null>(null)
const removing = ref<Assignment | null>(null)
const form = reactive({ subscriptionId: '', modelIds: [] as string[], defaultModelId: '', quota: '', purposes: ['assistant'] as S['AiPurpose'][] })
const busy = ref(false)
const error = ref('')

function open(a: Assignment | 'new') {
  editing.value = a
  error.value = ''
  if (a === 'new') Object.assign(form, { subscriptionId: '', modelIds: [], defaultModelId: '', quota: '', purposes: ['assistant'] })
  else Object.assign(form, { subscriptionId: a.subscriptionId ?? '', modelIds: [...a.modelIds], defaultModelId: a.defaultModelId, quota: a.monthlyTokenQuota == null ? '' : String(a.monthlyTokenQuota), purposes: [...a.purposes] })
}
function toggle<T>(list: T[], v: T) { const i = list.indexOf(v); i >= 0 ? list.splice(i, 1) : list.push(v) }

async function save() {
  busy.value = true
  error.value = ''
  try {
    if (!form.modelIds.includes(form.defaultModelId)) form.defaultModelId = form.modelIds[0] ?? ''
    const body = { subscriptionId: form.subscriptionId || null, modelIds: form.modelIds, defaultModelId: form.defaultModelId, monthlyTokenQuota: form.quota === '' ? null : Number(form.quota), purposes: form.purposes }
    const e = editing.value
    if (e && e !== 'new') await unwrap(api.PUT('/customers/{customerId}/ai-assignments/{assignmentId}', { params: { path: { customerId: props.customerId, assignmentId: e.id } }, body }))
    else await unwrap(api.POST('/customers/{customerId}/ai-assignments', { params: { path: { customerId: props.customerId } }, body }))
    editing.value = null
    push(t('ai.assign.saved'))
    void table.reload()
  } catch (err) {
    error.value = errorMessage(err)
  } finally {
    busy.value = false
  }
}
const remove = (a: Assignment) => async () => {
  await unwrap(api.DELETE('/customers/{customerId}/ai-assignments/{assignmentId}', { params: { path: { customerId: props.customerId, assignmentId: a.id } } }))
  push(t('ai.assign.removed'))
  void table.reload()
}
const subName = (id?: string | null) => subs.value.find((s) => s.value === id)?.label
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(a) => a.id" :caption="t('ai.assign.title')" :empty-title="t('ai.assign.empty')" :empty-text="t('ai.assign.empty_hint')" :empty-icon="Sparkles" :searchable="false">
    <template #actions><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('ai.assign.new') }}</Button></template>
    <template #empty-action><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('ai.assign.new') }}</Button></template>
    <template #cell-models="{ row }">
      <div class="stack-s">
        <span v-if="row.subscriptionId" class="small muted">{{ t('ai.assign.only_for', { name: subName(row.subscriptionId) ?? row.subscriptionId }) }}</span>
        <span v-for="m in row.models" :key="m.id" class="row"><strong>{{ m.displayName }}</strong><LocationBadge :location="m.location" :provider="m.providerName" compact /></span>
      </div>
    </template>
    <template #cell-defaultModelId="{ row }">{{ row.models.find((m) => m.id === row.defaultModelId)?.displayName ?? '–' }}</template>
    <template #cell-quota="{ row }">{{ row.monthlyTokenQuota == null ? t('ai.usage.no_limit') : formatCount(row.monthlyTokenQuota) }}</template>
    <template #cell-purposes="{ row }"><span class="row"><Badge v-for="p in row.purposes" :key="p">{{ t(`ai.purpose.${p}`) }}</Badge></span></template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ t('common.edit') }}</Button>
        <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
      </div>
    </template>
  </ListView>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('ai.assign.new') : t('ai.assign.edit')" :busy="busy" :error="error" :disabled="!form.modelIds.length" @close="editing = null" @submit="save">
    <SelectField v-model="form.subscriptionId" :label="t('ai.assign.scope')" :empty="t('ai.assign.scope_customer')" :options="subs" />
    <fieldset class="fs">
      <legend>{{ t('ai.assign.models') }}</legend>
      <label v-for="m in models" :key="m.id" class="chk">
        <input type="checkbox" :checked="form.modelIds.includes(m.id)" @change="toggle(form.modelIds, m.id)" />
        <span>{{ m.displayName }}</span><LocationBadge :location="m.location" :provider="m.providerName" compact />
      </label>
      <p v-if="!models.length" class="muted small">{{ t('ai.assign.no_models') }}</p>
    </fieldset>
    <SelectField v-model="form.defaultModelId" :label="t('ai.assign.default')" :options="models.filter((m) => form.modelIds.includes(m.id)).map((m) => ({ value: m.id, label: m.displayName }))" />
    <TextField v-model="form.quota" type="number" :min="0" :label="t('ai.assign.quota')" :hint="t('ai.assign.quota_hint')" />
    <fieldset class="fs">
      <legend>{{ t('ai.assign.purposes') }}</legend>
      <label v-for="p in purposesAll" :key="p" class="chk"><input type="checkbox" :checked="form.purposes.includes(p)" @change="toggle(form.purposes, p)" /><span>{{ t(`ai.purpose.${p}`) }}</span></label>
    </fieldset>
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('ai.assign.remove_title')" :text="t('ai.assign.remove_text')" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
</style>
