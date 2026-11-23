<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2, Eraser, Cpu } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import ListView from '@/components/domain/ListView.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

type Model = S['AiModel']
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const table = useTable<Model>((p) => unwrap(api.GET('/system/ai/models', { params: { query: query(p) } })), { sort: 'displayName' })
const columns = computed(() => [
  { key: 'displayName', label: t('common.name'), sortable: true },
  { key: 'location', label: t('ai.provider.location') },
  { key: 'capabilities', label: t('ai.model.capabilities'), hideSmall: true },
  { key: 'assignments', label: t('ai.model.assignments'), hideSmall: true },
  { key: 'enabled', label: t('ai.provider.enabled') },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const providers = ref<(S['AiProvider'])[]>([])
onMounted(async () => { providers.value = (await unwrap(api.GET('/system/ai/providers', { params: { query: query({ perPage: 100 }) } })).catch(() => ({ items: [] as S['AiProvider'][] }))).items })

const adding = ref(false)
const removing = ref<Model | null>(null)
const caps: S['AiCapability'][] = ['chat', 'logs', 'embeddings']
const form = reactive({ providerId: '', modelId: '', displayName: '', capabilities: ['chat', 'logs'] as S['AiCapability'][] })
const busy = ref(false)
const error = ref('')
const providerOptions = computed<Option[]>(() => providers.value.map((p) => ({ value: p.id, label: p.name })))

function toggleCap(c: S['AiCapability']) { const i = form.capabilities.indexOf(c); i >= 0 ? form.capabilities.splice(i, 1) : form.capabilities.push(c) }
async function save() {
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.POST('/system/ai/models', { body: { providerId: form.providerId, modelId: form.modelId, displayName: form.displayName, capabilities: form.capabilities, enabled: true } }))
    adding.value = false
    push(t('ai.model.saved'))
    void table.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
async function setEnabled(m: Model, enabled: boolean) {
  try {
    await unwrap(api.PATCH('/system/ai/models/{aiModelId}', { params: { path: { aiModelId: m.id } }, body: { enabled } }))
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}
const remove = (m: Model) => async () => {
  await unwrap(api.DELETE('/system/ai/models/{aiModelId}', { params: { path: { aiModelId: m.id } } }))
  push(t('ai.model.removed'))
  void table.reload()
}
function purge(m: Model) {
  confirmPlan({
    title: t('ai.model.purge_title', { name: m.displayName }),
    request: (confirm) => api.POST('/system/ai/models/{aiModelId}/purge', { params: { path: { aiModelId: m.id } }, body: { confirm } }),
    onDone: () => { push(t('ai.model.purged')); void table.reload() },
  })
}
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(m) => m.id" :caption="t('ai.tab.models')" :empty-title="t('ai.model.empty')" :empty-text="t('ai.model.empty_hint')" :empty-icon="Cpu">
    <template #actions><Button variant="primary" :icon="Plus" :disabled="!providers.length" @click="adding = true">{{ t('ai.model.new') }}</Button></template>
    <template #cell-displayName="{ row }"><div class="stack-s"><strong>{{ row.displayName }}</strong><span class="small muted"><code>{{ row.modelId }}</code> · {{ row.providerName }}</span></div></template>
    <template #cell-location="{ row }"><LocationBadge :location="row.location" :provider="row.providerName" /></template>
    <template #cell-capabilities="{ row }"><span class="row"><Badge v-for="c in row.capabilities" :key="c">{{ t(`ai.capability.${c}`) }}</Badge></span></template>
    <template #cell-assignments="{ row }">{{ row.assignments ?? 0 }}</template>
    <template #cell-enabled="{ row }"><Switch :model-value="row.enabled" :label="row.enabled ? t('automations.on') : t('automations.off')" @update:model-value="setEnabled(row, $event)" /></template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button v-if="row.location === 'local'" size="s" variant="ghost" :icon="Eraser" @click="purge(row)">{{ t('ai.model.purge') }}</Button>
        <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
      </div>
    </template>
  </ListView>
  <FormDialog v-if="adding" :title="t('ai.model.new')" :busy="busy" :error="error" @close="adding = false" @submit="save">
    <SelectField v-model="form.providerId" :label="t('ai.model.provider')" :options="providerOptions" :empty="t('common.choose')" required />
    <TextField v-model="form.modelId" :label="t('ai.model.model_id')" mono required :hint="t('ai.model.model_id_hint')" />
    <TextField v-model="form.displayName" :label="t('ai.model.display_name')" required />
    <fieldset class="fs"><legend>{{ t('ai.model.capabilities') }}</legend>
      <label v-for="c in caps" :key="c" class="chk"><input type="checkbox" :checked="form.capabilities.includes(c)" @change="toggleCap(c)" /><span>{{ t(`ai.capability.${c}`) }}</span></label>
    </fieldset>
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('ai.model.remove_title')" :text="t('ai.model.remove_text', { name: removing.displayName })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
</style>
