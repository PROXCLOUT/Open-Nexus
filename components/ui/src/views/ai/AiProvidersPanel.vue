<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Activity, Download, Cloud, KeyRound } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Dialog from '@/components/ui/Dialog.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import type { Job, S } from '@/api/types'

type Provider = S['AiProvider']
const { t } = useI18n()
const { push } = useToasts()

const table = useTable<Provider>((p) => unwrap(api.GET('/system/ai/providers', { params: { query: query(p) } })), { sort: 'name' })
const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  { key: 'type', label: t('ai.provider.type'), hideSmall: true },
  { key: 'location', label: t('ai.provider.location') },
  { key: 'status', label: t('common.status') },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const types: S['AiProviderType'][] = ['anthropic', 'openai', 'ollama', 'openai-compatible']

const editing = ref<Provider | 'new' | null>(null)
const removing = ref<Provider | null>(null)
const form = reactive({ type: 'ollama' as S['AiProviderType'], name: '', baseUrl: '', apiKey: '', location: 'local' as S['AiLocation'], enabled: true })
const busy = ref(false)
const error = ref('')
const needsUrl = computed(() => form.type === 'ollama' || form.type === 'openai-compatible')

function open(p: Provider | 'new') {
  editing.value = p
  error.value = ''
  if (p === 'new') Object.assign(form, { type: 'ollama', name: '', baseUrl: '', apiKey: '', location: 'local', enabled: false })
  else Object.assign(form, { type: p.type, name: p.name, baseUrl: p.baseUrl ?? '', apiKey: '', location: p.location, enabled: p.enabled })
}
function typeChanged(v: string) {
  form.type = v as S['AiProviderType']
  form.location = v === 'ollama' ? 'local' : 'external'
}
async function save() {
  busy.value = true
  error.value = ''
  try {
    const common = { name: form.name, baseUrl: form.baseUrl || null, location: form.location, enabled: form.enabled, ...(form.apiKey ? { apiKey: form.apiKey } : {}) }
    const e = editing.value
    if (e && e !== 'new') await unwrap(api.PATCH('/system/ai/providers/{providerId}', { params: { path: { providerId: e.id } }, body: common }))
    else await unwrap(api.POST('/system/ai/providers', { body: { type: form.type, ...common } }))
    editing.value = null
    push(t('ai.provider.saved'))
    void table.reload()
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}

const checking = ref<string | null>(null)
async function check(p: Provider) {
  checking.value = p.id
  try {
    const res = await unwrap(api.POST('/system/ai/providers/{providerId}/check', { params: { path: { providerId: p.id } } }))
    push(res.ok ? t('ai.provider.check_ok', { ms: res.latencyMs ?? 0, count: res.models?.length ?? 0 }) : t(`status.aiprovider.${res.status}`), res.ok ? 'ok' : 'danger')
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { checking.value = null }
}

// Ollama: pull a model with job progress
const pulling = ref<Provider | null>(null)
const pullModel = ref('')
const pullJob = ref('')
const pullError = ref('')
async function pull() {
  if (!pulling.value) return
  pullError.value = ''
  try {
    const job = (await unwrap(api.POST('/system/ai/providers/{providerId}/pull', { params: { path: { providerId: pulling.value.id } }, body: { model: pullModel.value.trim() } }))) as Job
    pullJob.value = job.id
  } catch (e) { pullError.value = errorMessage(e) }
}
function pulled(job: Job) { if (job.status === 'succeeded') push(t('ai.provider.pulled')) }
const remove = (p: Provider) => async () => {
  await unwrap(api.DELETE('/system/ai/providers/{providerId}', { params: { path: { providerId: p.id } } }))
  push(t('ai.provider.removed'))
  void table.reload()
}
</script>

<template>
  <p class="muted small intro">{{ t('ai.provider.intro') }}</p>
  <ListView :table="table" :columns="columns" :row-key="(p) => p.id" :caption="t('ai.tab.providers')" :empty-title="t('ai.provider.empty')" :empty-text="t('ai.provider.empty_hint')" :empty-icon="Cloud" :searchable="false">
    <template #actions><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('ai.provider.new') }}</Button></template>
    <template #empty-action><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('ai.provider.new') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s"><strong>{{ row.name }}</strong><span class="small muted">{{ row.baseUrl ?? t('ai.provider.default_url') }}</span>
        <span v-if="row.apiKeySet" class="small faint row"><KeyRound :size="12" aria-hidden="true" /> {{ t('ai.provider.key_set') }}</span></div>
    </template>
    <template #cell-type="{ row }">{{ t(`ai.provider.type_${row.type}`) }}</template>
    <template #cell-location="{ row }"><LocationBadge :location="row.location" :provider="row.name" /></template>
    <template #cell-status="{ row }">
      <div class="stack-s"><span class="row"><StatusBadge kind="aiprovider" :value="row.status" /><Badge v-if="!row.enabled">{{ t('ai.provider.disabled') }}</Badge></span>
        <span v-if="row.lastCheckedAt" class="small faint">{{ formatDate(row.lastCheckedAt) }}</span></div>
    </template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button size="s" variant="ghost" :icon="Activity" :busy="checking === row.id" @click="check(row)">{{ t('ai.provider.check') }}</Button>
        <Button v-if="row.type === 'ollama'" size="s" variant="ghost" :icon="Download" @click="pulling = row; pullModel = ''; pullJob = ''">{{ t('ai.provider.pull') }}</Button>
        <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ t('common.edit') }}</Button>
        <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
      </div>
    </template>
  </ListView>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('ai.provider.new') : t('ai.provider.edit')" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <SelectField :model-value="form.type" :label="t('ai.provider.type')" :hint="t('ai.provider.type_hint')" :help="t('ai.provider.type_help')" :options="types.map((x) => ({ value: x, label: t(`ai.provider.type_${x}`) }))" :disabled="editing !== 'new'" @update:model-value="typeChanged" />
    <TextField v-model="form.name" :label="t('common.name')" :hint="t('ai.provider.name_hint')" required />
    <TextField v-model="form.baseUrl" :label="t('ai.provider.base_url')" :hint="form.location === 'external' ? t('ai.provider.url_hint_external') : t('ai.provider.url_hint_local')" :required="needsUrl" mono :placeholder="'https://'" :example="t('ai.provider.url_example')" :help="t('ai.provider.url_help')" />
    <TextField v-if="form.type !== 'ollama'" v-model="form.apiKey" type="password" :label="t('ai.provider.api_key')" :hint="editing !== 'new' ? t('ai.provider.api_key_keep') : t('ai.provider.api_key_hint')" :help="t('ai.provider.api_key_help')" autocomplete="new-password" />
    <SelectField v-model="form.location" :label="t('ai.provider.location')" :options="[{ value: 'local', label: t('ai.location.local_short') }, { value: 'external', label: t('ai.location.external_short') }]" :hint="t('ai.provider.location_hint')" />
    <Switch v-model="form.enabled" :label="t('ai.provider.enabled')" :hint="t('ai.provider.enabled_hint')" />
  </FormDialog>

  <Dialog v-if="pulling" :title="t('ai.provider.pull_title', { name: pulling.name })" size="s" @close="pulling = null">
    <form id="pull" class="form" @submit.prevent="pull"><TextField v-model="pullModel" :label="t('ai.provider.pull_model')" :placeholder="'llama3.2:3b'" mono required :hint="t('ai.provider.pull_hint')" /></form>
    <p v-if="pullError" class="err" role="alert">{{ pullError }}</p>
    <JobProgress v-if="pullJob" :job-id="pullJob" @done="pulled" />
    <template #footer>
      <Button variant="ghost" @click="pulling = null">{{ t('common.close') }}</Button>
      <Button variant="primary" type="submit" form="pull" :disabled="!pullModel || !!pullJob">{{ t('ai.provider.pull') }}</Button>
    </template>
  </Dialog>
  <ConfirmDialog v-if="removing" :title="t('ai.provider.remove_title')" :text="t('ai.provider.remove_text', { name: removing.name })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.intro { margin-bottom: var(--sp-3); }
</style>
