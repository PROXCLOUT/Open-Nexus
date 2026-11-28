<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Lock, SlidersHorizontal, RotateCw } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query, useLoad } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import type { S, Service } from '@/api/types'

/** Environment variables. Secrets are write-only: the API never returns their value, and the form never prefills one. */
const props = defineProps<{ service: Service }>()
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const { run } = useJobAction()

type Env = S['EnvVar']
const table = useTable<Env>((p) => unwrap(api.GET('/services/{serviceId}/env', { params: { path: { serviceId: props.service.id }, query: query(p) } })), { sort: 'key', perPage: 50 })
const writable = computed(() => can('service.env.write'))
/** What the service really gets: shared variables of the environment, its own (they win) and what the system manages, each with its source. */
const effective = useLoad(() => unwrap(api.GET('/services/{serviceId}/env/effective', { params: { path: { serviceId: props.service.id } } })))
const SOURCE_TONE = { environment: 'info', service: 'ok', system: 'neutral' } as const
const columns = computed(() => [
  { key: 'key', label: t('env.key'), sortable: true },
  { key: 'value', label: t('env.value') },
  { key: 'updatedAt', label: t('common.updated'), hideSmall: true },
  ...(writable.value ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

const editing = ref<Env | 'new' | null>(null)
const removing = ref<Env | null>(null)
const form = reactive({ key: '', value: '', secret: false })
const busy = ref(false)
const error = ref('')
const restartNeeded = ref(false)

function open(e: Env | 'new') {
  editing.value = e
  error.value = ''
  Object.assign(form, e === 'new' ? { key: '', value: '', secret: false } : { key: e.key, value: e.secret ? '' : (e.value ?? ''), secret: e.secret })
}
async function save() {
  busy.value = true
  error.value = ''
  try {
    const res = await unwrap(api.PATCH('/services/{serviceId}/env', { params: { path: { serviceId: props.service.id } }, body: { set: [{ key: form.key.trim(), value: form.value, secret: form.secret }] } }))
    restartNeeded.value = restartNeeded.value || res.restartRequired
    editing.value = null
    push(t('env.saved'))
    void table.reload()
    void effective.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const remove = (v: Env) => async () => {
  const res = await unwrap(api.PATCH('/services/{serviceId}/env', { params: { path: { serviceId: props.service.id } }, body: { unset: [v.key] } }))
  restartNeeded.value = restartNeeded.value || res.restartRequired
  push(t('env.removed'))
  void table.reload()
  void effective.reload()
}
function restart() {
  void run(() => unwrap(api.POST('/services/{serviceId}/restart', { params: { path: { serviceId: props.service.id } } })), t('services.done_restart'), () => { restartNeeded.value = false })
}
</script>

<template>
  <div class="stack">
    <p class="muted small"><Lock :size="14" aria-hidden="true" /> {{ t('env.secret_note') }}</p>
    <div v-if="restartNeeded" class="banner" role="status">
      <span>{{ t('env.restart_needed') }}</span><Button size="s" variant="primary" :icon="RotateCw" @click="restart">{{ t('services.restart') }}</Button>
    </div>
    <ListView :table="table" :columns="columns" :row-key="(v) => v.key" :caption="t('env.title')" :empty-title="t('env.empty')" :empty-text="t('env.empty_hint')" :empty-icon="SlidersHorizontal">
      <template v-if="writable" #actions><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('env.add') }}</Button></template>
      <template v-if="writable" #empty-action><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('env.add') }}</Button></template>
      <template #cell-key="{ row }"><code>{{ row.key }}</code> <Badge v-if="row.managed" tone="info">{{ t('env.managed') }}</Badge></template>
      <template #cell-value="{ row }">
        <span v-if="row.secret" class="masked" :aria-label="t('env.secret_masked')"><Lock :size="12" aria-hidden="true" /> {{ '••••••••' }}</span>
        <code v-else class="val">{{ row.value }}</code>
      </template>
      <template #cell-updatedAt="{ row }">{{ formatDate(row.updatedAt, 'short') }}</template>
      <template #cell-actions="{ row }">
        <div v-if="!row.managed" class="row end">
          <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ row.secret ? t('env.replace') : t('common.edit') }}</Button>
          <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.remove') }}</Button>
        </div>
      </template>
    </ListView>

    <Card :title="t('envvars.effective_title')">
      <p class="small muted">{{ t('envvars.effective_intro') }}</p>
      <p v-if="!effective.data.value?.items.length" class="muted">{{ t('envvars.effective_empty') }}</p>
      <table v-else class="eff" :aria-label="t('envvars.effective_title')">
        <thead><tr><th>{{ t('env.key') }}</th><th>{{ t('env.value') }}</th><th>{{ t('envvars.source') }}</th></tr></thead>
        <tbody>
          <tr v-for="r in effective.data.value.items" :key="r.key">
            <td><code>{{ r.key }}</code></td>
            <td>
              <span v-if="r.secret" class="masked" :aria-label="t('env.secret_masked')"><Lock :size="12" aria-hidden="true" /> {{ '••••••••' }}</span>
              <code v-else class="val">{{ r.value }}</code>
            </td>
            <td><Badge :tone="SOURCE_TONE[r.source]">{{ t(`envvars.source.${r.source}`) }}</Badge> <span v-if="r.overrides" class="small muted">{{ t('envvars.overrides') }}</span></td>
          </tr>
        </tbody>
      </table>
    </Card>
  </div>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('env.add') : t('env.edit')" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <TextField v-model="form.key" :label="t('env.key')" :hint="t('env.key_hint')" :example="t('env.key_example')" mono required :disabled="editing !== 'new'" />
    <TextField v-model="form.value" :label="t('env.value')" :type="form.secret ? 'password' : 'text'" mono :autocomplete="'off'" :hint="editing !== 'new' && form.secret ? t('env.replace_hint') : t('env.value_hint')" />
    <Switch v-model="form.secret" :label="t('env.is_secret')" :hint="t('env.is_secret_hint')" :help="t('env.is_secret_help')" />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('env.remove_title')" :text="t('env.remove_text', { key: removing.key })" :confirm-label="t('common.remove')" danger :action="remove(removing)" @close="removing = null" />
</template>

<style scoped>
.banner { display: flex; justify-content: space-between; gap: var(--sp-3); align-items: center; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); flex-wrap: wrap; }
.masked { display: inline-flex; align-items: center; gap: 0.3rem; color: var(--text-2); letter-spacing: 0.1em; }
.val { overflow-wrap: anywhere; }
.eff { width: 100%; border-collapse: collapse; }
.eff th, .eff td { text-align: left; padding: var(--sp-1) var(--sp-2); border-bottom: 1px solid var(--border); }
</style>
