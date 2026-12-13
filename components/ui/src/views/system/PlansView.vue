<script setup lang="ts">
import { LIMIT_KEYS, LIMIT_DEFAULTS, type LimitKey } from '@/utils/limits'
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Layers, Plus, Pencil, Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import { ACCESS_KEYS, accessDefault } from '@/utils/access'
import type { S } from '@/api/types'

type Plan = S['ServicePlan']
const { t, te } = useI18n()
const { push } = useToasts()

const table = useTable<Plan>((p) => unwrap(api.GET('/plans', { params: { query: query(p) } })), { sort: 'name' })
const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  { key: 'limits', label: t('plans.limits'), hideSmall: true },
  { key: 'isolation', label: t('subscriptions.isolation'), hideSmall: true },
  { key: 'subscriptions', label: t('plans.subscriptions'), sortable: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const limitKeys = LIMIT_KEYS

const models = ref<S['AiModel'][]>([])
onMounted(async () => { models.value = (await unwrap(api.GET('/system/ai/models', { params: { query: query({ perPage: 100 }) } })).catch(() => ({ items: [] as S['AiModel'][] }))).items.filter((m) => m.enabled) })

const editing = ref<Plan | 'new' | null>(null)
const removing = ref<Plan | null>(null)
const form = reactive({
  name: '', description: '', isolation: 'standard' as S['Isolation'], selfService: false,
  limits: Object.fromEntries(limitKeys.map((k) => [k, ''])) as Record<LimitKey, string>,
  aiModels: [] as string[], aiQuota: '',
  access: { ssh: true, files: true, terminal: true, cron: true, externalDatabase: false, externalDatabaseAny: false, privateGit: false } as Record<(typeof ACCESS_KEYS)[number], boolean>,
})
const busy = ref(false)
const error = ref('')

function open(p: Plan | 'new') {
  editing.value = p
  error.value = ''
  const base = p === 'new' ? null : p
  form.name = base?.name ?? ''
  form.description = base?.description ?? ''
  form.isolation = base?.isolation ?? 'standard'
  form.selfService = base?.selfService ?? false
  for (const k of ACCESS_KEYS) form.access[k] = base?.access?.[k] ?? accessDefault(k)
  for (const k of limitKeys) form.limits[k] = String(base?.limits[k] ?? LIMIT_DEFAULTS[k])
  form.aiModels = [...(base?.ai?.modelIds ?? [])]
  form.aiQuota = base?.ai?.monthlyTokenQuota == null ? '' : String(base.ai.monthlyTokenQuota)
}
function toggleModel(id: string) { const i = form.aiModels.indexOf(id); i >= 0 ? form.aiModels.splice(i, 1) : form.aiModels.push(id) }

async function save() {
  busy.value = true
  error.value = ''
  try {
    const body: S['ServicePlanInput'] = {
      name: form.name, description: form.description || null, isolation: form.isolation, selfService: form.selfService, access: { ...form.access },
      limits: Object.fromEntries(limitKeys.map((k) => [k, Number(form.limits[k])])) as Record<LimitKey, number>,
      ai: form.aiModels.length ? { modelIds: form.aiModels, defaultModelId: form.aiModels[0], monthlyTokenQuota: form.aiQuota === '' ? null : Number(form.aiQuota), purposes: ['assistant'] } : null,
    }
    const e = editing.value
    if (e && e !== 'new') await unwrap(api.PUT('/plans/{planId}', { params: { path: { planId: e.id } }, body }))
    else await unwrap(api.POST('/plans', { body }))
    editing.value = null
    push(t('plans.saved'))
    void table.reload()
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}
const remove = (p: Plan) => async () => {
  await unwrap(api.DELETE('/plans/{planId}', { params: { path: { planId: p.id } } }))
  push(t('plans.removed'))
  void table.reload()
}
</script>

<template>
  <PageHeader :title="t('plans.title')" :subtitle="t('plans.subtitle')">
    <Button variant="primary" :icon="Plus" @click="open('new')">{{ t('plans.new') }}</Button>
  </PageHeader>
  <ListView :table="table" :columns="columns" :row-key="(p) => p.id" :caption="t('plans.title')" :empty-title="t('plans.empty')" :empty-text="t('plans.empty_hint')" :empty-icon="Layers">
    <template #empty-action><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('plans.new') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s"><strong>{{ row.name }}</strong><span v-if="row.description" class="small muted">{{ row.description }}</span><Badge v-if="row.selfService" tone="info">{{ t('plans.self_service') }}</Badge></div>
    </template>
    <template #cell-limits="{ row }"><span class="small">{{ t('plans.limits_summary', { cpu: row.limits.cpu, memory: row.limits.memoryMB, disk: row.limits.diskGB, services: row.limits.maxServices }) }}</span></template>
    <template #cell-isolation="{ row }">{{ t(`isolation.${row.isolation ?? 'standard'}`) }}</template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ t('common.edit') }}</Button>
        <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.delete') }}</Button>
      </div>
    </template>
  </ListView>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('plans.new') : t('plans.edit')" size="l" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <TextField v-model="form.name" :label="t('common.name')" :hint="t('plans.name_hint')" :example="t('plans.name_example')" required />
    <TextField v-model="form.description" :label="t('plans.description')" :hint="t('plans.description_hint')" />
    <div class="form-row">
      <TextField v-for="k in limitKeys" :key="k" v-model="form.limits[k]" type="number" :min="0" :label="t(`limits.${k}`)" :hint="t('plans.limit_hint')" :help="te(`limits.${k}_help`) ? t(`limits.${k}_help`) : undefined" required />
    </div>
    <div class="form-row">
      <SelectField v-model="form.isolation" :label="t('subscriptions.isolation')" :options="['standard', 'hardened', 'dedicated'].map((i) => ({ value: i, label: t(`isolation.${i}`) }))" :hint="t('plans.isolation_hint')" :help="t('plans.isolation_help')" />
    </div>
    <Switch v-model="form.selfService" :label="t('plans.self_service')" :hint="t('plans.self_service_hint')" />
    <fieldset class="access">
      <legend>{{ t('access.title') }}</legend>
      <p class="muted small">{{ t('access.plan_hint') }}</p>
      <Switch v-for="k in ACCESS_KEYS" :key="k" v-model="form.access[k]" :label="t(`access.${k}`)" :hint="t(`access.${k}_hint`)" :help="t(`access.${k}_help`)" />
    </fieldset>
    <fieldset v-if="models.length" class="fs">
      <legend>{{ t('plans.ai_defaults') }}</legend>
      <label v-for="m in models" :key="m.id" class="chk"><input type="checkbox" :checked="form.aiModels.includes(m.id)" @change="toggleModel(m.id)" /><span>{{ m.displayName }}</span></label>
      <TextField v-model="form.aiQuota" type="number" :min="0" :label="t('ai.assign.quota')" :hint="t('ai.assign.quota_hint')" />
    </fieldset>
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('plans.delete_title', { name: removing.name })" :text="t('plans.delete_text')" :confirm-label="t('common.delete')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.access { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-3); }
.access legend { font-weight: 600; padding: 0 var(--sp-2); }

.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
</style>
