<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Lock, SlidersHorizontal, FileUp } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Dialog from '@/components/ui/Dialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import { importAction, keyProblem, parseDotenv } from './envImport'
import type { S } from '@/api/types'

/**
 * Umgebung › Variablen: variables that ALL services of the environment get (a service may override a key; Service › Umgebung shows the
 * effective value and its source). Secrets are write-only. Applying is a plan first (which services restart), then a job.
 */
const props = defineProps<{ environmentId: string }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

type Var = S['EnvironmentVar']
const table = useTable<Var>((p) => unwrap(api.GET('/environments/{environmentId}/variables', { params: { path: { environmentId: props.environmentId }, query: query(p) } })), { sort: 'key', perPage: 100 })
const writable = computed(() => can('service.env.write'))
const columns = computed(() => [
  { key: 'key', label: t('env.key'), sortable: true },
  { key: 'value', label: t('env.value') },
  { key: 'updatedAt', label: t('common.updated'), hideSmall: true },
  ...(writable.value ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

/** Plan, confirm, job: the plan names the services that restart. */
function apply(body: { set?: { key: string; value: string; secret: boolean }[]; unset?: string[] }, title: string) {
  confirmPlan({
    title,
    request: (confirm) => api.PATCH('/environments/{environmentId}/variables', { params: { path: { environmentId: props.environmentId } }, body: { ...body, confirm } }),
    onDone: () => { push(t('envvars.applied')); void table.reload() },
  })
}

const editing = ref<Var | 'new' | null>(null)
const form = reactive({ key: '', value: '', secret: false })
const error = ref('')
const problem = computed(() => (editing.value === 'new' && form.key !== '' ? keyProblem(form.key) : null))
const keyError = computed(() => (problem.value ? t(`envvars.err.${problem.value}`) : ''))

function open(v: Var | 'new') {
  editing.value = v
  error.value = ''
  Object.assign(form, v === 'new' ? { key: '', value: '', secret: false } : { key: v.key, value: v.secret ? '' : (v.value ?? ''), secret: v.secret })
}
function save() {
  if (editing.value === 'new' && (keyProblem(form.key) !== null)) { error.value = keyError.value || t('envvars.err.invalid'); return }
  const entry = { key: form.key.trim(), value: form.value, secret: form.secret }
  editing.value = null
  apply({ set: [entry] }, t('envvars.apply_title'))
}
function remove(v: Var) { apply({ unset: [v.key] }, t('envvars.remove_title', { key: v.key })) }

// .env paste import with a preview of what happens to every line
const importing = ref(false)
const pasted = ref('')
const importSecret = ref(false)
const parsed = computed(() => parseDotenv(pasted.value))
const existing = computed(() => table.items.value.map((v) => ({ key: v.key, value: v.value, secret: v.secret })))
const rows = computed(() => parsed.value.map((p) => ({ ...p, action: p.problem ? null : importAction(p, existing.value) })))
const applicable = computed(() => rows.value.filter((r) => r.problem === null && r.action !== 'same'))
const blocked = computed(() => rows.value.some((r) => r.problem !== null))
function runImport() {
  const set = applicable.value.map((r) => ({ key: r.key, value: r.value, secret: importSecret.value || r.action === 'secret' }))
  importing.value = false
  pasted.value = ''
  apply({ set }, t('envvars.import_title'))
}
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('envvars.intro') }}</p>
    <p class="muted small"><Lock :size="14" aria-hidden="true" /> {{ t('env.secret_note') }}</p>
    <ListView :table="table" :columns="columns" :row-key="(v) => v.key" :caption="t('envvars.title')" :empty-title="t('envvars.empty')" :empty-text="t('envvars.empty_hint')" :empty-icon="SlidersHorizontal">
      <template v-if="writable" #actions>
        <Button :icon="FileUp" @click="importing = true">{{ t('envvars.import') }}</Button>
        <Button variant="primary" :icon="Plus" @click="open('new')">{{ t('env.add') }}</Button>
      </template>
      <template v-if="writable" #empty-action><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('env.add') }}</Button></template>
      <template #cell-key="{ row }"><code>{{ row.key }}</code> <Badge v-if="row.missing" tone="warn">{{ t('envvars.missing') }}</Badge></template>
      <template #cell-value="{ row }">
        <span v-if="row.secret" class="masked" :aria-label="t('env.secret_masked')"><Lock :size="12" aria-hidden="true" /> {{ '••••••••' }}</span>
        <code v-else class="val">{{ row.value }}</code>
      </template>
      <template #cell-updatedAt="{ row }">{{ formatDate(row.updatedAt, 'short') }}</template>
      <template #cell-actions="{ row }">
        <div class="row end">
          <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ row.secret ? t('env.replace') : t('common.edit') }}</Button>
          <Button size="s" variant="ghost" :icon="Trash2" @click="remove(row)">{{ t('common.remove') }}</Button>
        </div>
      </template>
    </ListView>
  </div>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('env.add') : t('env.edit')" :error="error" @close="editing = null" @submit="save">
    <TextField v-model="form.key" :label="t('env.key')" :hint="t('envvars.key_hint')" :help="t('envvars.key_help')" :example="t('envvars.key_example')" :error="keyError" mono required :disabled="editing !== 'new'" />
    <TextField v-model="form.value" :label="t('env.value')" :type="form.secret ? 'password' : 'text'" mono autocomplete="off" :hint="editing !== 'new' && form.secret ? t('env.replace_hint') : t('env.value_hint')" />
    <Switch v-model="form.secret" :label="t('env.is_secret')" :hint="t('env.is_secret_hint')" :help="t('env.is_secret_help')" />
  </FormDialog>

  <Dialog v-if="importing" :title="t('envvars.import_title')" @close="importing = false">
    <div class="stack">
      <p class="small muted">{{ t('envvars.import_hint') }}</p>
      <TextField v-model="pasted" multiline mono :rows="8" :label="t('envvars.import_label')" :hint="t('envvars.import_field_hint')" :help="t('envvars.import_help')" :example="t('envvars.import_example')" />
      <Switch v-model="importSecret" :label="t('envvars.import_secret')" :hint="t('envvars.import_secret_hint')" />
      <table v-if="rows.length" class="preview" :aria-label="t('envvars.import_preview')">
        <thead><tr><th>{{ t('env.key') }}</th><th>{{ t('envvars.preview_what') }}</th></tr></thead>
        <tbody>
          <tr v-for="r in rows" :key="r.line">
            <td><code>{{ r.key }}</code></td>
            <td><Badge v-if="r.problem" tone="danger">{{ t(`envvars.err.${r.problem}`) }}</Badge><Badge v-else :tone="r.action === 'same' ? 'neutral' : 'info'">{{ t(`envvars.action.${r.action}`) }}</Badge></td>
          </tr>
        </tbody>
      </table>
      <p v-if="blocked" class="err" role="alert">{{ t('envvars.import_blocked') }}</p>
    </div>
    <template #footer>
      <Button @click="importing = false">{{ t('common.cancel') }}</Button>
      <Button variant="primary" :disabled="blocked || applicable.length === 0" @click="runImport">{{ t('envvars.import_apply', { count: applicable.length }) }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.masked { display: inline-flex; align-items: center; gap: 0.3rem; color: var(--text-2); letter-spacing: 0.1em; }
.val { overflow-wrap: anywhere; }
.preview { width: 100%; border-collapse: collapse; }
.preview th, .preview td { text-align: left; padding: var(--sp-1) var(--sp-2); border-bottom: 1px solid var(--border); }
.err { color: var(--danger); margin: 0; }
</style>
