<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Trash2, Eraser, Cpu, Pencil } from 'lucide-vue-next'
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
import { formatEuro, parsePrice } from '@/utils/aiusage'
import type { S } from '@/api/types'

type Model = S['AiModel']
const { t, locale } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const table = useTable<Model>((p) => unwrap(api.GET('/system/ai/models', { params: { query: query(p) } })), { sort: 'displayName' })
const columns = computed(() => [
  { key: 'displayName', label: t('common.name'), sortable: true },
  { key: 'location', label: t('ai.provider.location') },
  { key: 'capabilities', label: t('ai.model.capabilities'), hideSmall: true },
  { key: 'price', label: t('ai.model.price'), hideSmall: true },
  { key: 'assignments', label: t('ai.model.assignments'), hideSmall: true },
  { key: 'enabled', label: t('ai.provider.enabled') },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const providers = ref<(S['AiProvider'])[]>([])
onMounted(async () => { providers.value = (await unwrap(api.GET('/system/ai/providers', { params: { query: query({ perPage: 100 }) } })).catch(() => ({ items: [] as S['AiProvider'][] }))).items })

const editing = ref<Model | 'new' | null>(null)
const removing = ref<Model | null>(null)
const caps: S['AiCapability'][] = ['chat', 'logs', 'embeddings']
const form = reactive({ providerId: '', modelId: '', slug: '', displayName: '', capabilities: ['chat', 'logs'] as S['AiCapability'][], priceIn: '', priceOut: '' })
const num = (v: number | null | undefined) => (v == null ? '' : String(v))
const busy = ref(false)
const error = ref('')
const providerOptions = computed<Option[]>(() => providers.value.map((p) => ({ value: p.id, label: p.name })))

function toggleCap(c: S['AiCapability']) { const i = form.capabilities.indexOf(c); i >= 0 ? form.capabilities.splice(i, 1) : form.capabilities.push(c) }
function open(m: Model | 'new') {
  editing.value = m
  error.value = ''
  if (m === 'new') Object.assign(form, { providerId: '', modelId: '', slug: '', displayName: '', capabilities: ['chat', 'logs'], priceIn: '', priceOut: '' })
  else Object.assign(form, { providerId: m.providerId, modelId: m.modelId, slug: m.slug, displayName: m.displayName, capabilities: [...m.capabilities], priceIn: num(m.priceInPerMTok), priceOut: num(m.priceOutPerMTok) })
}
async function save() {
  const e = editing.value
  const priceIn = parsePrice(form.priceIn)
  const priceOut = parsePrice(form.priceOut)
  if (priceIn === undefined || priceOut === undefined) { error.value = t('ai.model.price_invalid'); return }
  busy.value = true
  error.value = ''
  try {
    const common = { displayName: form.displayName, capabilities: form.capabilities, priceInPerMTok: priceIn, priceOutPerMTok: priceOut, ...(form.slug ? { slug: form.slug } : {}) }
    if (e && e !== 'new') await unwrap(api.PATCH('/system/ai/models/{aiModelId}', { params: { path: { aiModelId: e.id } }, body: common }))
    else await unwrap(api.POST('/system/ai/models', { body: { providerId: form.providerId, modelId: form.modelId, enabled: true, ...common } }))
    editing.value = null
    push(t('ai.model.saved'))
    void table.reload()
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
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
    <template #actions><Button variant="primary" :icon="Plus" :disabled="!providers.length" @click="open('new')">{{ t('ai.model.new') }}</Button></template>
    <template #cell-displayName="{ row }"><div class="stack-s"><strong>{{ row.displayName }}</strong><span class="small muted"><code>{{ row.modelId }}</code> · {{ row.providerName }}</span></div></template>
    <template #cell-location="{ row }"><LocationBadge :location="row.location" :provider="row.providerName" /></template>
    <template #cell-capabilities="{ row }"><span class="row"><Badge v-for="c in row.capabilities" :key="c">{{ t(`ai.capability.${c}`) }}</Badge></span></template>
    <template #cell-price="{ row }">
      <span v-if="row.priceInPerMTok == null && row.priceOutPerMTok == null" class="small faint">{{ t('ai.model.price_none') }}</span>
      <span v-else class="small tabular">{{ t('ai.model.price_value', { in: formatEuro(row.priceInPerMTok ?? 0, locale), out: formatEuro(row.priceOutPerMTok ?? 0, locale) }) }}</span>
    </template>
    <template #cell-assignments="{ row }">{{ row.assignments ?? 0 }}</template>
    <template #cell-enabled="{ row }"><Switch :model-value="row.enabled" :label="row.enabled ? t('automations.on') : t('automations.off')" @update:model-value="setEnabled(row, $event)" /></template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button v-if="row.location === 'local'" size="s" variant="ghost" :icon="Eraser" @click="purge(row)">{{ t('ai.model.purge') }}</Button>
        <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ t('common.edit') }}</Button>
        <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
      </div>
    </template>
  </ListView>
  <FormDialog v-if="editing" :title="editing === 'new' ? t('ai.model.new') : t('ai.model.edit')" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <SelectField v-model="form.providerId" :label="t('ai.model.provider')" :hint="t('ai.model.provider_hint')" :options="providerOptions" :empty="t('common.choose')" :disabled="editing !== 'new'" required />
    <TextField v-model="form.modelId" :label="t('ai.model.model_id')" mono required :disabled="editing !== 'new'" :hint="t('ai.model.model_id_hint')" :help="t('ai.model.model_id_help')" :example="t('ai.model.model_id_example')" />
    <TextField v-model="form.displayName" :label="t('ai.model.display_name')" required :hint="t('ai.model.display_name_hint')" :help="t('ai.model.display_name_help')" :example="t('ai.model.display_name_example')" />
    <TextField v-model="form.slug" :label="t('ai.model.slug')" mono :hint="t('ai.model.slug_hint')" :help="t('ai.model.slug_help')" :example="t('ai.model.slug_example')" />
    <fieldset class="fs"><legend>{{ t('ai.model.capabilities') }}</legend>
      <label v-for="c in caps" :key="c" class="chk"><input type="checkbox" :checked="form.capabilities.includes(c)" @change="toggleCap(c)" /><span>{{ t(`ai.capability.${c}`) }}</span></label>
      <p class="small faint">{{ t('ai.model.capabilities_help') }}</p>
    </fieldset>
    <TextField v-model="form.priceIn" :label="t('ai.model.price_in')" mono :hint="t('ai.model.price_in_hint')" :help="t('ai.model.price_help')" :example="t('ai.model.price_in_example')" />
    <TextField v-model="form.priceOut" :label="t('ai.model.price_out')" mono :hint="t('ai.model.price_out_hint')" :help="t('ai.model.price_help')" :example="t('ai.model.price_out_example')" />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('ai.model.remove_title')" :text="t('ai.model.remove_text', { name: removing.displayName })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
</style>
