<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowLeft, Download, History, Save, Search } from 'lucide-vue-next'
import { ApiError, api, errorMessage } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { filesApi, type FileScope } from '@/views/files/filesApi'
import { baseName, classifySaveError, languageFor } from '@/views/files/filePath'
import { formatBytes, formatDate } from '@/utils/format'
import { viewOnly } from '@/api/impersonation'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Dialog from '@/components/ui/Dialog.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import CodeEditor from './CodeEditor.vue'

/** One open file: load, edit, save with `expectedMtime`, conflict dialog, restore of the state before saving, unsaved-changes guard. */
const props = defineProps<{ scope: FileScope; path: string; canWrite: boolean }>()
const emit = defineEmits<{ close: []; dirty: [dirty: boolean]; saved: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const { confirmPlan } = useDialogs()

const loading = ref(true)
const error = ref('')
/** 'too_large' | 'not_text' | 'binary' => read-only view with download */
const readonlyReason = ref<'' | 'binary' | 'too_large' | 'not_text'>('')
const text = ref('')
const original = ref('')
const mtime = ref<string | null>(null)
const size = ref(0)
const ephemeral = ref(false)
const downloadUrl = ref<string | null>(null)
const saving = ref(false)
const conflict = ref<{ current: string | null } | null>(null)
const saved = ref<{ backupId: string | null; snapshotId: string | null; at: string } | null>(null)
const editor = useTemplateRef<InstanceType<typeof CodeEditor>>('editor')

const name = computed(() => baseName(props.path))
const lang = computed(() => languageFor(name.value))
const dirty = computed(() => !readonlyReason.value && text.value !== original.value)
const readOnly = computed(() => !!readonlyReason.value || !props.canWrite || viewOnly.value)

watch(dirty, (d) => emit('dirty', d), { immediate: true })

async function load() {
  loading.value = true
  error.value = ''
  readonlyReason.value = ''
  saved.value = null
  try {
    const f = await filesApi.read(props.scope, props.path)
    mtime.value = f.mtime
    size.value = f.size
    ephemeral.value = f.ephemeral
    downloadUrl.value = f.downloadUrl ?? null
    if (f.binary || f.content == null) readonlyReason.value = f.binary ? 'binary' : 'too_large'
    text.value = original.value = f.content ?? ''
  } catch (e) {
    const code = e instanceof ApiError ? e.problem.code : ''
    if (code === 'files.not_text') readonlyReason.value = 'not_text'
    else if (code === 'files.too_large') readonlyReason.value = 'too_large'
    else error.value = errorMessage(e)
    text.value = original.value = ''
  } finally { loading.value = false }
}

async function save(overwrite = false) {
  if (readOnly.value || saving.value || (!dirty.value && !overwrite)) return
  saving.value = true
  try {
    const r = await filesApi.save(props.scope, props.path, text.value, overwrite ? (conflict.value?.current ?? mtime.value) : mtime.value)
    mtime.value = r.mtime
    size.value = r.size
    original.value = text.value
    conflict.value = null
    saved.value = { backupId: r.backupId ?? null, snapshotId: r.snapshotId, at: new Date().toISOString() }
    push(t('files.saved_toast'))
    emit('saved')
  } catch (e) {
    const code = e instanceof ApiError ? e.problem.code : undefined
    if (classifySaveError(code) === 'conflict') {
      // The API names the current mtime in the problem params; without it a reload is the only safe way.
      const cur = e instanceof ApiError ? ((e.problem.params?.mtime ?? e.problem.params?.currentMtime) as string | undefined) : undefined
      conflict.value = { current: cur ?? null }
    } else push(errorMessage(e), 'danger')
  } finally { saving.value = false }
}

/** "Overwrite" after a conflict: fetch the current mtime first, then save over it. */
async function overwrite() {
  try {
    const cur = conflict.value?.current ?? (await filesApi.read(props.scope, props.path)).mtime
    conflict.value = { current: cur }
    await save(true)
  } catch (e) { push(errorMessage(e), 'danger'); conflict.value = null }
}

async function reloadFromServer() {
  conflict.value = null
  await load()
}

function restoreBefore() {
  const id = saved.value?.backupId ?? saved.value?.snapshotId
  if (!id) return
  confirmPlan({
    title: t('files.restore_title', { name: name.value }),
    request: (confirm) => api.POST('/backups/{backupId}/restore', { params: { path: { backupId: id } }, body: { confirm, mode: 'files', paths: [props.path], overwrite: true } }),
    onDone: () => { push(t('files.restored_toast')); void load() },
  })
}

async function download() {
  try {
    const link = await filesApi.download(props.scope, props.path)
    window.location.assign(link.url)
  } catch (e) { push(errorMessage(e), 'danger') }
}

function back() {
  if (dirty.value && !window.confirm(t('files.unsaved_confirm'))) return
  emit('close')
}

function beforeUnload(e: BeforeUnloadEvent) {
  if (dirty.value) { e.preventDefault(); e.returnValue = '' }
}
onMounted(() => { window.addEventListener('beforeunload', beforeUnload); void load() })
onBeforeUnmount(() => { window.removeEventListener('beforeunload', beforeUnload); emit('dirty', false) })
watch(() => props.path, () => void load())
defineExpose({ dirty })
</script>

<template>
  <div class="pane">
    <header class="bar">
      <Button size="s" variant="ghost" :icon="ArrowLeft" @click="back">{{ t('files.back_to_list') }}</Button>
      <h2 class="name"><span class="mono">{{ name }}</span></h2>
      <Badge v-if="dirty" tone="warn" dot>{{ t('files.unsaved') }}</Badge>
      <Badge v-else-if="readOnly" tone="neutral">{{ t('files.read_only') }}</Badge>
      <span class="meta muted">{{ formatBytes(size) }}<span v-if="mtime">{{ " | " }}{{ formatDate(mtime) }}</span></span>
      <span class="grow" />
      <Button size="s" :icon="Search" @click="editor?.openSearch()">{{ t('files.search_replace') }}</Button>
      <Button v-if="downloadUrl || readonlyReason" size="s" :icon="Download" @click="download">{{ t('files.download') }}</Button>
      <Button variant="primary" size="s" :icon="Save" :busy="saving" :disabled="readOnly || !dirty" @click="save()">{{ t('files.save') }}</Button>
    </header>

    <p v-if="readonlyReason" class="note" role="status">{{ t(`files.ro_${readonlyReason}`) }}</p>
    <p v-else-if="viewOnly" class="note" role="status">{{ t('impersonation.read_only') }}</p>
    <p v-if="ephemeral" class="note warn" role="status">{{ t('files.ephemeral_banner') }}</p>
    <div v-if="saved" class="note ok" role="status">
      <span>{{ t('files.saved_banner') }}</span>
      <Button v-if="saved.backupId || saved.snapshotId" size="s" variant="ghost" :icon="History" @click="restoreBefore">{{ t('files.restore_before') }}</Button>
      <span v-else class="muted">{{ t('files.saved_no_snapshot') }}</span>
    </div>
    <p v-if="error" class="err" role="alert">{{ error }}</p>

    <Skeleton v-if="loading" :lines="10" />
    <CodeEditor v-else-if="!readonlyReason && !error" ref="editor" v-model="text" :lang="lang" :readonly="readOnly" :doc-key="path" class="code" @save="save()" />
    <p class="hintline muted">{{ t('files.editor_keys') }}</p>

    <Dialog v-if="conflict" :title="t('files.conflict_title')" @close="conflict = null">
      <p>{{ t('files.conflict_text') }}</p>
      <template #footer>
        <Button variant="ghost" @click="conflict = null">{{ t('common.cancel') }}</Button>
        <Button @click="reloadFromServer">{{ t('files.conflict_reload') }}</Button>
        <Button variant="danger" :busy="saving" @click="overwrite">{{ t('files.conflict_overwrite') }}</Button>
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.pane { display: grid; gap: var(--sp-3); grid-template-rows: auto auto auto auto minmax(0, 1fr) auto; }
.bar { display: flex; align-items: center; gap: var(--sp-2); flex-wrap: wrap; }
.name { margin: 0; font-size: var(--fs); }
.meta { font-size: var(--fs-s); }
.grow { flex: 1; }
.note { margin: 0; padding: var(--sp-2) var(--sp-3); border-radius: var(--radius); background: var(--surface-2); border: 1px solid var(--border); display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.note.warn { border-color: var(--warn); }
.note.ok { border-color: var(--ok); }
.code { height: clamp(22rem, 62vh, 48rem); border: 1px solid var(--border-strong); border-radius: var(--radius); overflow: hidden; }
.hintline { margin: 0; font-size: var(--fs-s); }
</style>
