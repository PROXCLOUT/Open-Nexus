<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ClipboardPaste, Plus } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import StackVariableRows from './StackVariableRows.vue'
import { variableNameValid, variableRows, variableServices, type VariableRow } from './stacks'
import type { ComposeStack, S } from '@/api/types'

/** Variables per Compose service. Values of secrets are never shown again; a changed value applies after a restart of the stack. */
const props = defineProps<{ stack: ComposeStack; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()

const vars = useLoad(() => unwrap(api.GET('/stacks/{stackId}/variables', { params: { path: { stackId: props.stack.id } } })))
const services = computed(() => variableServices(vars.data.value, props.stack))
const rowsOf = (s: string) => variableRows(vars.data.value, s)
const path = computed(() => ({ params: { path: { stackId: props.stack.id } } }))

// set or edit one variable
const editing = ref<{ service: string; existing: VariableRow | null } | null>(null)
const form = reactive({ name: '', value: '', secret: false })
const busy = ref(false)
const error = ref('')
function openSet(service: string, row: VariableRow | null = null) {
  editing.value = { service, existing: row }
  form.name = row?.name ?? ''
  form.value = row && !row.secret ? (row.value ?? '') : ''
  form.secret = row?.secret ?? false
  error.value = ''
}
const nameError = computed(() => (form.name !== '' && !variableNameValid(form.name) ? t('stacks.variables.name_invalid') : ''))
const canSubmit = computed(() => variableNameValid(form.name))

async function submitSet() {
  const e = editing.value
  if (!e || !variableNameValid(form.name)) return
  busy.value = true
  error.value = ''
  try {
    // an empty value of an existing secret means "keep it"; the value is only sent when typed
    const entry = { service: e.service, name: form.name, secret: form.secret, ...(form.value !== '' || !e.existing?.secret ? { value: form.value } : {}) }
    vars.data.value = await unwrap(api.PUT('/stacks/{stackId}/variables', { ...path.value, body: { set: [entry] } }))
    editing.value = null
    push(t('stacks.variables.saved'))
    emit('changed')
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}

const removing = ref<VariableRow | null>(null)
async function remove() {
  const r = removing.value
  if (!r) return
  vars.data.value = await unwrap(api.PUT('/stacks/{stackId}/variables', { ...path.value, body: { delete: [{ service: r.service, name: r.name }] } }))
  push(t('stacks.variables.deleted'))
  emit('changed')
}

// paste a .env block
const importing = ref<string | null>(null)
const imp = reactive({ text: '', overwrite: true, secret: 'auto' })
const result = ref<S['StackVariablesImportResult']>()
function openImport(service: string) { importing.value = service; imp.text = ''; imp.overwrite = true; imp.secret = 'auto'; result.value = undefined; error.value = '' }
async function submitImport() {
  if (!importing.value || imp.text.trim() === '') return
  busy.value = true
  error.value = ''
  try {
    const res = await unwrap(api.POST('/stacks/{stackId}/variables/import', { ...path.value, body: { service: importing.value, text: imp.text, overwrite: imp.overwrite, secret: imp.secret === 'auto' ? null : imp.secret === 'secret' } }))
    result.value = res
    vars.data.value = res.variables
    imp.text = '' // the pasted values are not kept in the page
    emit('changed')
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}
</script>

<template>
  <LoadState :loading="vars.loading.value" :error="vars.error.value" :ready="!!vars.data.value" :lines="5" @retry="vars.reload">
    <div v-if="vars.data.value" class="stack" data-test="stack-variables">
      <p v-if="vars.data.value.dirty || stack.envDirty" class="note" role="status" data-test="stack-vars-dirty">{{ t('stacks.variables.dirty') }}</p>
      <p v-if="vars.data.value.missing.length" class="miss" role="alert" data-test="stack-vars-missing">{{ t('stacks.variables.missing_banner', { count: vars.data.value.missing.length, variables: vars.data.value.missing.join(', ') }) }}</p>
      <p class="small muted">{{ t('stacks.variables.intro') }}</p>
      <p v-if="!services.length" class="muted">{{ t('stacks.variables.no_services') }}</p>
      <Card v-for="s in services" :key="s" :title="s">
        <template v-if="canManage" #actions>
          <Button size="s" :icon="ClipboardPaste" :data-test="`stack-vars-import-${s}`" @click="openImport(s)">{{ t('stacks.variables.import') }}</Button>
          <Button size="s" variant="primary" :icon="Plus" :data-test="`stack-vars-add-${s}`" @click="openSet(s)">{{ t('stacks.variables.add') }}</Button>
        </template>
        <StackVariableRows :rows="rowsOf(s)" :service="s" :can-manage="canManage" @edit="(r) => openSet(s, r)" @remove="(r) => (removing = r)" />
      </Card>
    </div>
  </LoadState>

  <FormDialog v-if="editing" :title="editing.existing ? t('stacks.variables.edit_title', { name: editing.existing.name }) : t('stacks.variables.add_title', { service: editing.service })" :busy="busy" :error="error" :disabled="!canSubmit" size="m" @close="editing = null" @submit="submitSet">
    <TextField v-model="form.name" :label="t('stacks.variables.name')" :error="nameError" :disabled="!!editing.existing" mono required autocomplete="off" />
    <TextField v-model="form.value" :label="t('stacks.variables.value')" :hint="editing.existing?.secret ? t('stacks.variables.keep_secret') : undefined" :type="form.secret ? 'password' : 'text'" mono autocomplete="off" />
    <Switch v-model="form.secret" :label="t('stacks.variables.secret_switch')" :hint="t('stacks.variables.secret_hint')" />
  </FormDialog>

  <FormDialog v-if="importing" :title="t('stacks.variables.import_title', { service: importing })" :submit-label="t('stacks.variables.import_submit')" :busy="busy" :error="error" :hide-submit="!!result" size="l" @close="importing = null" @submit="submitImport">
    <template v-if="result">
      <p role="status" data-test="stack-import-result">{{ t('stacks.variables.import_done', { imported: result.imported, updated: result.updated, skipped: result.skipped.length }) }}</p>
      <ul v-if="result.skipped.length" class="plain skipped" data-test="stack-import-skipped">
        <li v-for="(s, i) in result.skipped" :key="i">{{ s.line ? t('stacks.variables.skipped_line', { line: s.line }) : t('stacks.variables.skipped_unknown') }}: {{ t(`stacks.variables.reason.${s.reason ?? 'syntax'}`) }}</li>
      </ul>
    </template>
    <template v-else>
      <p class="small muted">{{ t('stacks.variables.import_text') }}</p>
      <TextField v-model="imp.text" :label="t('stacks.variables.import_label')" multiline :rows="10" mono autocomplete="off" data-test="stack-import-text" />
      <Switch v-model="imp.overwrite" :label="t('stacks.variables.overwrite')" />
      <SelectField v-model="imp.secret" :label="t('stacks.variables.import_secret')" :options="[{ value: 'auto', label: t('stacks.variables.secret_auto') }, { value: 'secret', label: t('stacks.variables.secret_all') }, { value: 'plain', label: t('stacks.variables.secret_none') }]" />
    </template>
  </FormDialog>

  <ConfirmDialog v-if="removing" :title="t('stacks.variables.delete_title', { name: removing.name })" :text="t('stacks.variables.delete_text')" :confirm-label="t('common.delete')" danger :action="remove" @close="removing = null" />
</template>

<style scoped>
.note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
.miss { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--danger); border-radius: var(--radius); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); color: var(--danger); }
.skipped { display: grid; gap: var(--sp-1); }
</style>
