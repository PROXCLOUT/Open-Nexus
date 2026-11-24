<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { FlaskConical, ShieldCheck, Trash2, Pencil, AlertTriangle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { formatBytes, formatDate } from '@/utils/format'
import Drawer from '@/components/ui/Drawer.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Target details: repository state, check (`restic check`), edit, test again, remove (plan, then confirm; data at the target stays). */
const props = defineProps<{ target: S['BackupTarget'] }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const repo = ref<S['ResticRepositoryStatus']>()
const error = ref('')
const readData = ref('none')
const editing = ref(false)
const form = ref({ name: props.target.name, customerSelectable: props.target.customerSelectable ?? false })
const busy = ref(false)
const tested = ref<S['BackupTargetTestResult']>()

onMounted(async () => {
  try { repo.value = await unwrap(api.GET('/system/backup-targets/{backupTargetId}/repository', { params: { path: { backupTargetId: props.target.id } } })) } catch (e) { error.value = errorMessage(e) }
})
const check = () => run(() => unwrap(api.POST('/system/backup-targets/{backupTargetId}/repository/check', { params: { path: { backupTargetId: props.target.id } }, body: { readData } as never })), t('backuptargets.check_done'), () => emit('changed'))
async function test() {
  busy.value = true
  error.value = ''
  try { tested.value = await unwrap(api.POST('/system/backup-targets/{backupTargetId}/test', { params: { path: { backupTargetId: props.target.id } } })); emit('changed') } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
async function save() {
  busy.value = true
  try {
    await unwrap(api.PATCH('/system/backup-targets/{backupTargetId}', { params: { path: { backupTargetId: props.target.id } }, body: { name: form.value.name.trim(), customerSelectable: form.value.customerSelectable } as never }))
    editing.value = false
    push(t('backuptargets.saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function remove() {
  confirmPlan({
    title: t('backuptargets.delete_title', { name: props.target.name }),
    request: (confirm) => api.DELETE('/system/backup-targets/{backupTargetId}', { params: { path: { backupTargetId: props.target.id } }, body: { confirm } }),
    onDone: () => { push(t('backuptargets.deleted')); emit('changed'); emit('close') },
  })
}
</script>

<template>
  <Drawer :title="target.name" side="right" @close="emit('close')">
    <div class="stack">
      <p class="row"><Badge>{{ t(`backuptargets.type_${target.type}`) }}</Badge><Badge :tone="target.status === 'ok' ? 'ok' : target.status === 'unreachable' ? 'danger' : 'warn'" dot>{{ t(`backuptargets.tstatus_${target.status}`) }}</Badge></p>
      <p v-for="(w, i) in target.warnings ?? []" :key="i" class="box warnb small" role="note"><AlertTriangle :size="16" aria-hidden="true" /> {{ t(w.key, (w.params ?? {}) as Record<string, string>) }}</p>

      <dl class="facts">
        <dt>{{ t('backuptargets.used') }}</dt><dd>{{ formatBytes(target.usedBytes) }} · {{ t('backuptargets.snapshots', { n: target.snapshotCount ?? 0 }) }}</dd>
        <dt>{{ t('backuptargets.last_test') }}</dt><dd>{{ formatDate(target.lastTestAt) }}</dd>
        <dt>{{ t('backuptargets.last_success') }}</dt><dd>{{ formatDate(target.lastSuccessAt) }}</dd>
        <dt>{{ t('backuptargets.caps') }}</dt><dd>{{ t('backuptargets.caps_text', { write: target.capabilities.write ? t('backuptargets.yes') : t('backuptargets.no'), read: target.capabilities.read ? t('backuptargets.yes') : t('backuptargets.no'), del: target.capabilities.delete ? t('backuptargets.yes') : t('backuptargets.no') }) }}</dd>
        <template v-if="repo">
          <dt>{{ t('backuptargets.repo_raw') }}</dt><dd>{{ formatBytes(repo.rawBytes) }} / {{ formatBytes(repo.storedBytes) }}</dd>
          <dt>{{ t('backuptargets.repo_check') }}</dt><dd>{{ repo.lastCheckAt ? `${formatDate(repo.lastCheckAt)} · ${repo.lastCheckResult ? t(`backuptargets.test_${repo.lastCheckResult}`) : ''}` : t('backuptargets.never') }}</dd>
          <dt>{{ t('backuptargets.repo_locks') }}</dt><dd>{{ repo.locks }} · {{ t('backuptargets.object_lock') }}: {{ repo.objectLock }}</dd>
        </template>
      </dl>
      <p v-if="error" class="err" role="alert">{{ error }}</p>

      <section class="stack-s" :aria-label="t('backuptargets.repo_check')">
        <SelectField v-model="readData" :label="t('backuptargets.read_data')" :options="['none', 'subset', 'all'].map((x) => ({ value: x, label: t(`backuptargets.read_${x}`) }))" :hint="t('backuptargets.read_data_hint')" :help="t('backuptargets.read_data_help')" :example="t('backuptargets.read_none')" />
        <Button :icon="ShieldCheck" @click="check">{{ t('backuptargets.run_check') }}</Button>
      </section>

      <div v-if="tested" class="stack-s" role="status">
        <p v-for="c in tested.checks" :key="c.id" :class="c.ok ? 'ok' : 'err'">{{ c.ok ? '✓' : '✗' }} {{ t(`backuptargets.check_${c.id}`) }}</p>
        <p v-for="(w, i) in tested.warnings ?? []" :key="i" class="box warnb small"><AlertTriangle :size="16" aria-hidden="true" /> {{ t(w.key, (w.params ?? {}) as Record<string, string>) }}</p>
      </div>
      <div class="row">
        <Button :icon="FlaskConical" :busy="busy" @click="test">{{ t('backuptargets.test_again') }}</Button>
        <Button :icon="Pencil" @click="editing = true">{{ t('common.edit') }}</Button>
        <Button variant="danger" :icon="Trash2" @click="remove">{{ t('common.delete') }}</Button>
      </div>
      <p class="small muted">{{ t('backuptargets.delete_note') }}</p>
    </div>

    <FormDialog v-if="editing" :title="t('backuptargets.edit_title')" :busy="busy" :error="error" @close="editing = false" @submit="save">
      <TextField v-model="form.name" :label="t('backuptargets.name')" :hint="t('backuptargets.name_hint')" :help="t('backuptargets.name_help')" :example="t('backuptargets.name_example')" required />
      <Switch v-model="form.customerSelectable" :label="t('backuptargets.customer_selectable')" :hint="t('backuptargets.customer_selectable_hint')" :help="t('backuptargets.customer_selectable_help')" />
    </FormDialog>
  </Drawer>
</template>

<style scoped>
.facts { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-3); margin: 0; }
.facts dt { color: var(--text-2); }
.facts dd { margin: 0; }
.box { display: flex; gap: var(--sp-2); align-items: center; padding: var(--sp-2) var(--sp-3); border-radius: var(--radius); border: 1px solid var(--border); margin: 0; }
.box.danger { border-color: var(--danger); background: color-mix(in srgb, var(--danger) 10%, var(--surface)); }
.box.warnb { border-color: var(--warn); background: color-mix(in srgb, var(--warn) 9%, var(--surface)); }
.ok { color: var(--ok); margin: 0; }
</style>
