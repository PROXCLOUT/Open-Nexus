<script setup lang="ts">
import { computed, ref, watch, type Component } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  Archive, ArrowDown, ArrowUp, ChevronsUpDown, Copy, Download, File, FileArchive, FileCode, FileImage, FilePlus, FileText, Folder, FolderInput, FolderPlus,
  Link2, Lock, PackageOpen, Pencil, RefreshCw, Trash2, Upload, Home, Search, AlertTriangle, ShieldCheck,
} from 'lucide-vue-next'
import { ApiError, errorMessage } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { viewOnly } from '@/api/impersonation'
import { filesApi, isPlan, type FileOpBody, type FileScope } from '@/views/files/filesApi'
import {
  baseName, breadcrumbs, classifyUpload, deleteNeedsPlan, fileKind, filterEntries, isExtractable, isValidName, joinPath, normalizePath, parentPath, pruneSelection,
  rangeSelection, sortEntries, toggleAll, toggleSelection, TEXT_UPLOAD_LIMIT, type FileEntry, type FileKind, type SortDir, type SortKey,
} from '@/views/files/filePath'
import { formatBytes, formatDate } from '@/utils/format'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Dialog from '@/components/ui/Dialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import TextField from '@/components/ui/TextField.vue'
import FileEditorPane from './FileEditorPane.vue'
import FolderPickerDialog from './FolderPickerDialog.vue'
import ChmodDialog from './ChmodDialog.vue'

/** File manager of one environment (or one service root): path bar, list, upload, folder/file actions, editor. */
const props = defineProps<{ scope: FileScope; canWrite: boolean }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { push } = useToasts()
const { confirmPlan } = useDialogs()

// ── Location lives in the URL (?path=/a/b&file=/a/b/x.php), so views are linkable and Back works ──
const q = (k: string) => { const v = route.query[k]; return typeof v === 'string' ? v : '' }
const path = computed(() => normalizePath(q('path') || '/'))
const openFile = computed(() => q('file') || '')
function go(p: string, file = '') {
  const query = { ...route.query, path: p === '/' ? undefined : p, file: file || undefined }
  void router.push({ path: route.path, query })
}

// ── Listing ──
const listing = ref<S['FileListing'] | null>(null)
const loading = ref(true)
const error = ref('')
const filter = ref('')
const sortKey = ref<SortKey>('name')
const sortDir = ref<SortDir>('asc')
const selected = ref<Set<string>>(new Set())
const anchor = ref<string | null>(null)

async function load() {
  loading.value = true
  error.value = ''
  try {
    listing.value = await filesApi.list(props.scope, path.value)
  } catch (e) {
    listing.value = null
    error.value = errorMessage(e)
  } finally { loading.value = false }
}
watch([path, () => props.scope.environmentId, () => props.scope.serviceId], () => { selected.value = new Set(); filter.value = ''; void load() }, { immediate: true })

const entries = computed(() => listing.value?.entries ?? [])
const visible = computed(() => sortEntries(filterEntries(entries.value, filter.value), sortKey.value, sortDir.value))
const order = computed(() => visible.value.map((e) => e.name))
watch(entries, (list) => { selected.value = pruneSelection(selected.value, list.map((e) => e.name)) })
const selectedEntries = computed(() => entries.value.filter((e) => selected.value.has(e.name)))
const single = computed(() => (selectedEntries.value.length === 1 ? selectedEntries.value[0] : null))
const allSelected = computed(() => order.value.length > 0 && order.value.every((n) => selected.value.has(n)))
const someSelected = computed(() => selected.value.size > 0 && !allSelected.value)
const crumbs = computed(() => breadcrumbs(path.value))
const write = computed(() => props.canWrite && !viewOnly.value)
const fullPath = (e: Pick<FileEntry, 'name'>) => joinPath(path.value, e.name)

function sortBy(k: SortKey) {
  if (sortKey.value === k) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  else { sortKey.value = k; sortDir.value = 'asc' }
}
const ariaSort = (k: SortKey) => (sortKey.value === k ? (sortDir.value === 'asc' ? 'ascending' : 'descending') : 'none')

function select(e: FileEntry, ev: MouseEvent | KeyboardEvent) {
  if (ev.shiftKey) selected.value = rangeSelection(order.value, anchor.value, e.name)
  else { selected.value = toggleSelection(selected.value, e.name); anchor.value = e.name }
}

const ICONS: Record<FileKind, Component> = { folder: Folder, link: Link2, image: FileImage, archive: FileArchive, code: FileCode, text: FileText, file: File }

function openEntry(e: FileEntry) {
  if (e.type === 'dir') go(fullPath(e))
  else if (e.type === 'file') go(path.value, fullPath(e))
}

// ── Generic operation helper: immediate result, or a plan that needs confirming ──
const busy = ref(false)
async function runOp(body: FileOpBody, doneText: string, title: string) {
  busy.value = true
  try {
    const r = await filesApi.op(props.scope, body)
    if (isPlan(r)) {
      confirmPlan({ title, initialPlan: r, request: filesApi.opRequest(props.scope, body), onDone: () => { push(doneText); void load() } })
    } else { push(doneText); await load() }
  } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = false }
}

// ── Name dialogs: new folder, new file, rename, compress ──
type NameKind = 'folder' | 'file' | 'rename' | 'compress'
const nameDlg = ref<{ kind: NameKind; value: string; error: string; busy: boolean } | null>(null)
function askName(kind: NameKind, value = '') { nameDlg.value = { kind, value, error: '', busy: false } }
async function submitName() {
  const d = nameDlg.value
  if (!d) return
  const name = d.value.trim()
  if (!isValidName(name)) { d.error = t('files.err_name'); return }
  d.busy = true
  d.error = ''
  try {
    if (d.kind === 'folder') {
      await filesApi.op(props.scope, { op: 'mkdir', target: joinPath(path.value, name) })
      push(t('files.done_mkdir'))
    } else if (d.kind === 'file') {
      await filesApi.save(props.scope, joinPath(path.value, name), '', null)
      nameDlg.value = null
      await load()
      go(path.value, joinPath(path.value, name))
      return
    } else if (d.kind === 'rename' && single.value) {
      await filesApi.op(props.scope, { op: 'move', paths: [fullPath(single.value)], target: joinPath(path.value, name) })
      push(t('files.done_rename'))
    } else if (d.kind === 'compress') {
      await filesApi.op(props.scope, { op: 'compress', paths: selectedEntries.value.map(fullPath), target: joinPath(path.value, name) })
      push(t('files.done_compress'))
    }
    nameDlg.value = null
    selected.value = new Set()
    await load()
  } catch (e) { d.error = errorMessage(e) } finally { if (nameDlg.value) nameDlg.value.busy = false }
}
const nameTitle = computed(() => (nameDlg.value ? t(`files.name_title_${nameDlg.value.kind}`) : ''))

// ── Move / copy ──
const picker = ref<'move' | 'copy' | null>(null)
async function pickTarget(target: string) {
  const mode = picker.value
  picker.value = null
  if (!mode) return
  const paths = selectedEntries.value.map(fullPath)
  await runOp({ op: mode, paths, target }, t(mode === 'move' ? 'files.done_move' : 'files.done_copy'), t(mode === 'move' ? 'files.move' : 'files.copy'))
  selected.value = new Set()
}

// ── Permissions ──
const chmod = ref<{ error: string; busy: boolean } | null>(null)
async function applyChmod(mode: string, recursive: boolean) {
  if (!chmod.value) return
  chmod.value.busy = true
  chmod.value.error = ''
  try {
    await filesApi.op(props.scope, { op: 'chmod', paths: selectedEntries.value.map(fullPath), mode, recursive })
    push(t('files.done_chmod'))
    chmod.value = null
    await load()
  } catch (e) { if (chmod.value) chmod.value.error = errorMessage(e) } finally { if (chmod.value) chmod.value.busy = false }
}

// ── Delete: one file = simple confirmation; folders or several = plan, then confirm (ADR-0017: recoverable via backups) ──
const delSingle = ref<FileEntry | null>(null)
function askDelete() {
  const list = selectedEntries.value
  if (list.length === 0) return
  if (deleteNeedsPlan(list)) {
    confirmPlan({
      title: t('files.delete_title', { count: list.length }),
      request: filesApi.opRequest(props.scope, { op: 'delete', paths: list.map(fullPath), recursive: true }),
      onDone: () => { push(t('files.done_delete')); selected.value = new Set(); void load() },
    })
  } else delSingle.value = list[0]
}

// ── Extract, download ──
const extractTarget = computed(() => (single.value && isExtractable(single.value.name) ? single.value : null))
const extract = () => extractTarget.value && runOp({ op: 'extract', paths: [fullPath(extractTarget.value)], target: path.value }, t('files.done_extract'), t('files.extract'))
async function download(e: FileEntry) {
  try { window.location.assign((await filesApi.download(props.scope, fullPath(e))).url) } catch (err) { push(errorMessage(err), 'danger') }
}

// ── Upload: drag & drop and button. Text (UTF-8, up to 5 MiB) goes through the content endpoint; binary needs the upload relay. ──
const dragging = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)
const uploading = ref(false)
const askOverwrite = ref<{ files: File[] } | null>(null)

async function onDrop(ev: DragEvent) {
  dragging.value = false
  const files = [...(ev.dataTransfer?.files ?? [])]
  if (files.length && write.value) await startUpload(files)
}
async function onPick(ev: Event) {
  const input = ev.target as HTMLInputElement
  const files = [...(input.files ?? [])]
  input.value = ''
  if (files.length) await startUpload(files)
}
async function startUpload(files: File[]) {
  const existing = new Set(entries.value.filter((e) => e.type === 'file').map((e) => e.name))
  if (files.some((f) => existing.has(f.name))) askOverwrite.value = { files }
  else await doUpload(files, false)
}
async function doUpload(files: File[], overwrite: boolean) {
  askOverwrite.value = null
  uploading.value = true
  const byName = new Map(entries.value.map((e) => [e.name, e]))
  let ok = 0
  try {
    for (const f of files) {
      const ex = byName.get(f.name)
      if (ex && !overwrite) continue
      try {
        const bytes = new Uint8Array(await f.arrayBuffer())
        const kind = classifyUpload(f, bytes)
        if (kind === 'too_large') { push(t('files.upload_too_large', { name: f.name }), 'danger'); continue }
        if (kind === 'text') {
          await filesApi.save(props.scope, joinPath(path.value, f.name), new TextDecoder().decode(bytes), ex?.mtime ?? null)
        } else {
          await filesApi.upload(props.scope, path.value, f, overwrite)
        }
        ok++
      } catch (e) {
        const status = e instanceof ApiError ? e.problem.status : 0
        // The binary relay is not there yet (404/501/415, or the connection ends): say so calmly, once.
        if (status === 404 || status === 405 || status === 415 || status === 501 || !(e instanceof ApiError)) push(t('files.upload_binary_later', { name: f.name }), 'info')
        else push(`${f.name}: ${errorMessage(e)}`, 'danger')
      }
    }
  } finally { uploading.value = false }
  if (ok > 0) push(t('files.done_upload', { count: ok }))
  await load()
}

const parent = computed(() => (path.value === '/' ? null : parentPath(path.value)))
</script>

<template>
  <FileEditorPane v-if="openFile" :scope="scope" :path="openFile" :can-write="write" @close="go(path)" @saved="load" />
  <div v-else class="fm" @dragover.prevent="write && (dragging = true)" @dragleave.self="dragging = false" @drop.prevent="onDrop">
    <p v-if="listing?.ephemeral" class="banner warn" role="status"><AlertTriangle :size="18" aria-hidden="true" /> {{ t('files.ephemeral_banner') }}</p>

    <div class="bar">
      <nav class="crumbs" :aria-label="t('files.path')">
        <template v-for="(c, i) in crumbs" :key="c.path">
          <button type="button" class="crumb" :aria-current="i === crumbs.length - 1 ? 'location' : undefined" @click="go(c.path)">
            <Home v-if="c.root" :size="15" aria-hidden="true" /><span :class="{ 'sr-only': c.root }">{{ c.root ? t('files.root') : c.name }}</span>
          </button>
          <span v-if="i < crumbs.length - 1" class="sep" aria-hidden="true">{{ '/' }}</span>
        </template>
      </nav>
      <span class="grow" />
      <label class="filter">
        <Search :size="15" aria-hidden="true" />
        <input v-model="filter" type="search" class="control" :placeholder="t('files.filter')" :aria-label="t('files.filter')" />
      </label>
      <Button size="s" :icon="RefreshCw" :busy="loading" @click="load">{{ t('files.reload') }}</Button>
    </div>

    <div v-if="write" class="actions">
      <Button variant="primary" :icon="Upload" :busy="uploading" @click="fileInput?.click()">{{ t('files.upload') }}</Button>
      <input ref="fileInput" type="file" multiple class="sr-only" tabindex="-1" :aria-label="t('files.upload')" @change="onPick" />
      <Button :icon="FolderPlus" @click="askName('folder')">{{ t('files.new_folder') }}</Button>
      <Button :icon="FilePlus" @click="askName('file')">{{ t('files.new_file') }}</Button>
      <span class="muted limit">{{ t('files.upload_limit', { mib: TEXT_UPLOAD_LIMIT / 1048576 }) }}</span>
    </div>

    <div v-if="selected.size > 0" class="selbar" role="toolbar" :aria-label="t('files.selection_actions')">
      <strong>{{ t('files.selected', { count: selected.size }) }}</strong>
      <Button v-if="single" size="s" :icon="Download" @click="download(single)">{{ t('files.download') }}</Button>
      <template v-if="write">
        <Button v-if="single" size="s" :icon="Pencil" @click="askName('rename', single.name)">{{ t('files.rename') }}</Button>
        <Button size="s" :icon="FolderInput" @click="picker = 'move'">{{ t('files.move') }}</Button>
        <Button size="s" :icon="Copy" @click="picker = 'copy'">{{ t('files.copy') }}</Button>
        <Button size="s" :icon="Lock" @click="chmod = { error: '', busy: false }">{{ t('files.chmod') }}</Button>
        <Button v-if="extractTarget" size="s" :icon="PackageOpen" :busy="busy" @click="extract">{{ t('files.extract') }}</Button>
        <Button size="s" :icon="Archive" @click="askName('compress', `${single ? single.name : baseName(path === '/' ? 'archiv' : path)}.zip`)">{{ t('files.compress') }}</Button>
        <Button size="s" variant="danger" :icon="Trash2" @click="askDelete">{{ t('files.delete') }}</Button>
      </template>
      <span class="muted safe"><ShieldCheck :size="14" aria-hidden="true" /> {{ t('files.delete_safe') }}</span>
    </div>

    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <Skeleton v-else-if="loading && !listing" :lines="8" />
    <template v-else-if="listing">
      <div class="wrap" :class="{ drop: dragging }">
        <table v-if="entries.length > 0">
          <caption class="sr-only">{{ t('files.caption', { path }) }}</caption>
          <thead>
            <tr>
              <th scope="col" class="sel"><input type="checkbox" :checked="allSelected" :indeterminate="someSelected" :aria-label="t('files.select_all')" @change="selected = toggleAll(order, selected)" /></th>
              <th scope="col" :aria-sort="ariaSort('name')">
                <button type="button" class="sort" @click="sortBy('name')">{{ t('files.col_name') }}<ArrowUp v-if="sortKey === 'name' && sortDir === 'asc'" :size="13" aria-hidden="true" /><ArrowDown v-else-if="sortKey === 'name'" :size="13" aria-hidden="true" /><ChevronsUpDown v-else :size="13" aria-hidden="true" /></button>
              </th>
              <th scope="col" class="end" :aria-sort="ariaSort('size')">
                <button type="button" class="sort" @click="sortBy('size')">{{ t('files.col_size') }}<ArrowUp v-if="sortKey === 'size' && sortDir === 'asc'" :size="13" aria-hidden="true" /><ArrowDown v-else-if="sortKey === 'size'" :size="13" aria-hidden="true" /><ChevronsUpDown v-else :size="13" aria-hidden="true" /></button>
              </th>
              <th scope="col" class="hide" :aria-sort="ariaSort('mtime')">
                <button type="button" class="sort" @click="sortBy('mtime')">{{ t('files.col_modified') }}<ArrowUp v-if="sortKey === 'mtime' && sortDir === 'asc'" :size="13" aria-hidden="true" /><ArrowDown v-else-if="sortKey === 'mtime'" :size="13" aria-hidden="true" /><ChevronsUpDown v-else :size="13" aria-hidden="true" /></button>
              </th>
              <th scope="col" class="hide" :aria-sort="ariaSort('mode')">
                <button type="button" class="sort" @click="sortBy('mode')">{{ t('files.col_mode') }}<ArrowUp v-if="sortKey === 'mode' && sortDir === 'asc'" :size="13" aria-hidden="true" /><ArrowDown v-else-if="sortKey === 'mode'" :size="13" aria-hidden="true" /><ChevronsUpDown v-else :size="13" aria-hidden="true" /></button>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="parent !== null">
              <td class="sel" />
              <td colspan="4"><button type="button" class="name" @click="go(parent)"><Folder :size="17" aria-hidden="true" class="ic folder" />{{ t('files.up') }}</button></td>
            </tr>
            <tr v-for="e in visible" :key="e.name" :class="{ on: selected.has(e.name) }">
              <td class="sel"><input type="checkbox" :checked="selected.has(e.name)" :aria-label="t('files.select_one', { name: e.name })" @click="select(e, $event)" /></td>
              <td>
                <button type="button" class="name" :disabled="e.type === 'symlink'" @click="openEntry(e)">
                  <component :is="ICONS[fileKind(e)]" :size="17" aria-hidden="true" class="ic" :class="fileKind(e)" /><span class="nm">{{ e.name }}</span>
                </button>
                <span v-if="e.linkTarget" class="muted lt"><span aria-hidden="true">{{ '→' }}</span> {{ e.linkTarget }}</span>
              </td>
              <td class="end num">{{ e.type === 'dir' ? '–' : formatBytes(e.size) }}</td>
              <td class="hide num">{{ formatDate(e.mtime) }}</td>
              <td class="hide mono">{{ e.mode }}</td>
            </tr>
          </tbody>
        </table>
        <EmptyState v-else :icon="Folder" :title="t('files.empty_title')" :text="write ? t('files.empty_text_write') : t('files.empty_text')">
          <Button v-if="write" variant="primary" :icon="Upload" @click="fileInput?.click()">{{ t('files.upload') }}</Button>
        </EmptyState>
        <p v-if="entries.length > 0 && visible.length === 0" class="muted pad">{{ t('files.no_match') }}</p>
        <div v-if="dragging" class="dropmsg" aria-hidden="true"><Upload :size="28" /> {{ t('files.drop_here') }}</div>
      </div>
      <p v-if="listing.truncated" class="muted">{{ t('files.truncated') }}</p>
    </template>

    <FormDialog v-if="nameDlg" :title="nameTitle" :busy="nameDlg.busy" :error="nameDlg.error" :submit-label="t(nameDlg.kind === 'rename' ? 'files.rename' : nameDlg.kind === 'compress' ? 'files.compress' : 'files.create')" @close="nameDlg = null" @submit="submitName">
      <TextField v-model="nameDlg.value" :label="t(`files.name_label_${nameDlg.kind}`)" required :hint="t(`files.name_hint_${nameDlg.kind}`)" :example="t(`files.name_example_${nameDlg.kind}`)" autocomplete="off" />
    </FormDialog>

    <FolderPickerDialog v-if="picker" :scope="scope" :title="t(picker === 'move' ? 'files.move_title' : 'files.copy_title', { count: selected.size })" :confirm-label="t('files.pick')" :start="path" :exclude="selectedEntries.filter((e) => e.type === 'dir').map(fullPath)" @close="picker = null" @pick="pickTarget" />

    <ChmodDialog v-if="chmod" :title="t('files.chmod_title', { count: selected.size })" :mode="single?.mode ?? '0644'" :folders="selectedEntries.some((e) => e.type === 'dir')" :busy="chmod.busy" :error="chmod.error" @close="chmod = null" @submit="applyChmod" />

    <ConfirmDialog v-if="delSingle" :title="t('files.delete_title', { count: 1 })" :text="t('files.delete_text_one', { name: delSingle.name })" :confirm-label="t('files.delete')" danger :action="() => filesApi.op(scope, { op: 'delete', paths: [fullPath(delSingle!)] })" @close="delSingle = null" @done="delSingle = null; selected = new Set(); push(t('files.done_delete')); load()" />

    <Dialog v-if="askOverwrite" :title="t('files.overwrite_title')" @close="askOverwrite = null">
      <p>{{ t('files.overwrite_text') }}</p>
      <template #footer>
        <Button variant="ghost" @click="askOverwrite = null">{{ t('common.cancel') }}</Button>
        <Button @click="doUpload(askOverwrite.files, false)">{{ t('files.overwrite_skip') }}</Button>
        <Button variant="danger" @click="doUpload(askOverwrite.files, true)">{{ t('files.overwrite_yes') }}</Button>
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.fm { display: grid; gap: var(--sp-3); }
.banner { margin: 0; display: flex; gap: var(--sp-2); align-items: center; padding: var(--sp-3); border-radius: var(--radius); background: var(--surface-2); border: 1px solid var(--warn); }
.bar, .actions, .selbar { display: flex; align-items: center; gap: var(--sp-2); flex-wrap: wrap; }
.grow { flex: 1; }
.crumbs { display: flex; align-items: center; flex-wrap: wrap; gap: 2px; min-width: 0; }
.crumb { all: unset; display: inline-flex; align-items: center; gap: 4px; cursor: pointer; padding: 0.3rem 0.5rem; min-height: 2rem; box-sizing: border-box; border-radius: var(--radius-s); color: var(--accent); }
.crumb:hover { background: var(--accent-soft); }
.crumb:focus-visible { outline: 2px solid var(--focus); }
.crumb[aria-current] { color: var(--text); font-weight: 600; }
.sep { color: var(--text-3); }
.filter { display: inline-flex; align-items: center; gap: var(--sp-2); }
.filter .control { width: 12rem; }
.limit { font-size: var(--fs-s); }
.selbar { padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--accent-soft); }
.safe { display: inline-flex; align-items: center; gap: 4px; font-size: var(--fs-s); margin-left: auto; }
.wrap { position: relative; overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); }
.wrap.drop { border-color: var(--accent); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 28%, transparent); }
.dropmsg { position: absolute; inset: 0; display: grid; place-content: center; justify-items: center; gap: var(--sp-2); background: color-mix(in srgb, var(--surface) 88%, transparent); font-weight: 600; color: var(--accent); pointer-events: none; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0.2rem var(--sp-3); height: var(--row-h, 2.75rem); border-bottom: 1px solid var(--border); }
thead th { background: var(--surface-2); position: sticky; top: 0; font-size: var(--fs-s); }
tbody tr:last-child td { border-bottom: 0; }
tbody tr:hover { background: var(--surface-2); }
tr.on { background: var(--accent-soft); }
.end { text-align: right; }
.num { font-variant-numeric: tabular-nums; white-space: nowrap; }
.sel { width: 2.5rem; }
.sel input { width: 1.1rem; height: 1.1rem; }
.sort { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; font-weight: 600; }
.sort:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.name { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: var(--sp-2); min-height: 2rem; max-width: 100%; }
.name:disabled { cursor: default; }
.name:hover:not(:disabled) .nm { text-decoration: underline; color: var(--accent); }
.name:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; border-radius: var(--radius-s); }
.nm { overflow-wrap: anywhere; }
.ic { flex: none; color: var(--text-2); }
.ic.folder { color: var(--accent); }
.lt { font-size: var(--fs-s); margin-left: var(--sp-2); }
.pad { padding: var(--sp-3); margin: 0; }
@media (max-width: 720px) { .hide { display: none; } .filter .control { width: 8rem; } }
</style>
