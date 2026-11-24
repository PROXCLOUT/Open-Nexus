<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Shuffle, Save } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { entryProblems, isAliasSource, parseEntries } from '@/utils/mail'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import { EXAMPLE } from '@/utils/mail'
import type { S } from '@/api/types'

type Alias = S['MailAlias']
const props = defineProps<{ domain: S['MailDomain']; canManage: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const path = computed(() => ({ mailDomainId: props.domain.id }))
const table = useTable<Alias>((p) => unwrap(api.GET('/mail/domains/{mailDomainId}/aliases', { params: { path: path.value, query: query(p) } })), { sort: 'source', perPage: 25 })
const columns = computed(() => [
  { key: 'source', label: t('mail.alias.source'), sortable: true },
  { key: 'destinations', label: t('mail.alias.destinations') },
  { key: 'enabled', label: t('common.status'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

// create / edit
const editing = ref<Alias | 'new' | null>(null)
const form = reactive({ source: '', destinations: '', keepCopy: false, enabled: true })
const busy = ref(false)
const formError = ref('')
const entries = computed(() => parseEntries(form.destinations))
const addr = (s: string) => /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]{2,}$/.test(s)
const problems = computed(() => entryProblems(entries.value, addr))
const valid = computed(() => (editing.value !== 'new' || isAliasSource(form.source.trim())) && entries.value.length > 0 && problems.value.invalid.length === 0)
function open(a: Alias | 'new') {
  editing.value = a
  formError.value = ''
  Object.assign(form, a === 'new' ? { source: '', destinations: '', keepCopy: false, enabled: true } : { source: a.source, destinations: a.destinations.join('\n'), keepCopy: a.keepCopy ?? false, enabled: a.enabled })
}
async function save() {
  busy.value = true
  formError.value = ''
  try {
    const cur = editing.value
    if (cur === 'new') await unwrap(api.POST('/mail/domains/{mailDomainId}/aliases', { params: { path: path.value }, body: { source: form.source.trim(), destinations: entries.value, keepCopy: form.keepCopy } }))
    else if (cur) await unwrap(api.PATCH('/mail/domains/{mailDomainId}/aliases/{aliasId}', { params: { path: { ...path.value, aliasId: cur.id } }, body: { destinations: entries.value, keepCopy: form.keepCopy, enabled: form.enabled } }))
    editing.value = null
    push(t('mail.alias.saved'))
    void table.reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
const removing = ref<Alias | null>(null)
const remove = (a: Alias) => async () => {
  await unwrap(api.DELETE('/mail/domains/{mailDomainId}/aliases/{aliasId}', { params: { path: { ...path.value, aliasId: a.id } } }))
  push(t('mail.alias.deleted'))
  void table.reload()
}

// catch-all
const catchAll = ref('')
watch(() => props.domain.catchAll, (v) => { catchAll.value = v ?? '' }, { immediate: true })
const caBusy = ref(false)
const caError = ref('')
async function saveCatchAll() {
  caBusy.value = true
  caError.value = ''
  try {
    await unwrap(api.PATCH('/mail/domains/{mailDomainId}', { params: { path: path.value }, body: { catchAll: catchAll.value.trim() || null } }))
    push(t('mail.catchall.saved'))
    emit('changed')
  } catch (e) { caError.value = errorMessage(e) } finally { caBusy.value = false }
}
</script>

<template>
  <div class="stack">
    <Card :title="t('mail.catchall.title')">
      <p class="muted">{{ t('mail.catchall.intro') }}</p>
      <form class="stack" @submit.prevent="saveCatchAll">
        <TextField v-model="catchAll" type="email" :disabled="!canManage" :label="t('mail.settings.catch_all')" :hint="t('mail.settings.catch_all_hint')" :help="t('mail.settings.catch_all_help')" :example="EXAMPLE.address" :placeholder="EXAMPLE.address" />
        <p v-if="caError" class="err" role="alert">{{ caError }}</p>
        <div class="row"><Button v-if="canManage" type="submit" variant="primary" :icon="Save" :busy="caBusy">{{ t('common.save') }}</Button></div>
      </form>
    </Card>

    <Card :title="t('mail.alias.title')" flush>
      <ListView :table="table" :columns="columns" :row-key="(a) => a.id" :caption="t('mail.alias.title')" :empty-title="t('mail.alias.empty')" :empty-text="t('mail.alias.empty_text')" :empty-icon="Shuffle">
        <template v-if="canManage" #actions><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('mail.alias.create') }}</Button></template>
        <template v-if="canManage" #empty-action><Button variant="primary" :icon="Plus" @click="open('new')">{{ t('mail.alias.create') }}</Button></template>
        <template #cell-source="{ row }"><strong>{{ row.address ?? `${row.source}@${domain.domain}` }}</strong></template>
        <template #cell-destinations="{ row }">{{ row.destinations.join(', ') }}<span v-if="row.keepCopy" class="muted small"> {{ t('mail.alias.keep_copy_short') }}</span></template>
        <template #cell-enabled="{ row }"><Badge :tone="row.enabled ? 'ok' : 'neutral'">{{ row.enabled ? t('status.common.active') : t('mail.alias.paused') }}</Badge></template>
        <template #cell-actions="{ row }">
          <div v-if="canManage" class="row end">
            <Button size="s" variant="ghost" :icon="Pencil" @click="open(row)">{{ t('common.edit') }}</Button>
            <Button size="s" variant="ghost" :icon="Trash2" @click="removing = row">{{ t('common.delete') }}</Button>
          </div>
        </template>
      </ListView>
    </Card>
  </div>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('mail.alias.create') : t('mail.alias.edit')" :busy="busy" :error="formError" :disabled="!valid" size="l" @close="editing = null" @submit="save">
    <TextField v-model="form.source" required :disabled="editing !== 'new'" autocomplete="off" :label="t('mail.alias.source')" :hint="t('mail.alias.source_hint', { domain: domain.domain })" :help="t('mail.alias.source_help')" :example="t('mail.alias.source_example')" :placeholder="t('mail.alias.source_example')" />
    <TextField v-model="form.destinations" multiline :rows="4" required :label="t('mail.alias.destinations')" :hint="t('mail.alias.destinations_hint')" :help="t('mail.alias.destinations_help')" :example="EXAMPLE.address" :placeholder="EXAMPLE.address" :error="problems.invalid.length ? t('mail.forward.invalid', { entry: problems.invalid[0] }) : undefined" />
    <Switch v-model="form.keepCopy" :label="t('mail.alias.keep_copy')" :hint="t('mail.alias.keep_copy_hint')" />
    <Switch v-if="editing !== 'new'" v-model="form.enabled" :label="t('mail.alias.enabled')" :hint="t('mail.alias.enabled_hint')" />
  </FormDialog>
  <ConfirmDialog v-if="removing" :title="t('mail.alias.delete')" :text="t('mail.alias.delete_text', { address: removing.address ?? removing.source })" :confirm-label="t('common.delete')" danger :action="remove(removing)" @close="removing = null" @done="removing = null" />
</template>

<style scoped>
p { margin-block: 0 var(--sp-2); }
</style>
