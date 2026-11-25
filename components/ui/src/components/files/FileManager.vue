<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  AlertTriangle, Archive, ArrowUp, ClipboardPaste, Copy, CopyPlus, Download, Eye, EyeOff, File, FilePlus, Folder, FolderInput, FolderPlus, FolderTree, Info, LayoutGrid,
  List, Lock, PackageOpen, Pencil, Plus, RefreshCw, Scissors, Search, Trash2, Upload, X, EllipsisVertical, ChevronRight, HardDrive, RotateCw, FolderOpen,
} from 'lucide-vue-next'
import { ApiError, errorMessage } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { viewOnly } from '@/api/impersonation'
import { filesApi, isPlan, type FileOpBody, type FileScope } from '@/views/files/filesApi'
import {
  baseName, breadcrumbs, classifyUpload, deleteNeedsPlan, editability, filterEntries, isExtractable, isValidName, joinPath, normalizePath, parentPath, pruneSelection,
  sortEntries, toggleAll, toggleSelection, TEXT_UPLOAD_LIMIT, type FileEntry, type SortDir, type SortKey,
} from '@/views/files/filePath'
import {
  canDropInto, clickSelection, DRAG_MIME, duplicateName, isDesktopDrag, isImageName, moveCursor, totalSize, type ShortcutAction,
} from '@/views/files/fileUi'
import { flattenTree, useFileTree } from '@/views/files/fileTree'
import { formatBytes } from '@/utils/format'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Dialog from '@/components/ui/Dialog.vue'
import Drawer from '@/components/ui/Drawer.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import TextField from '@/components/ui/TextField.vue'
import FileEditorPane from './FileEditorPane.vue'
import FolderPickerDialog from './FolderPickerDialog.vue'
import ChmodDialog from './ChmodDialog.vue'
import FileTree from './FileTree.vue'
import FileList, { type Editing } from './FileList.vue'
import FileContextMenu, { type MenuItem } from './FileContextMenu.vue'
import FileIcon from './FileIcon.vue'
import FilePropertiesPanel from './FilePropertiesPanel.vue'
import FilePreviewDialog from './FilePreviewDialog.vue'
import UploadQueue, { type UploadItem } from './UploadQueue.vue'

/**
 * File manager of one environment (or one service root) in the style of an IDE explorer: folder tree on the left, path bar,
 * toolbar, list or tiles, context menu, keyboard, drag and drop, upload queue, editor tabs.
 */
const props = defineProps<{ scope: FileScope; canWrite: boolean }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { push } = useToasts()
const { confirmPlan } = useDialogs()

// ── Preferences (per browser; storage may be unavailable) ──
function readPref(key: string, fallback: string): string { try { return localStorage.getItem(`nexus.files.${key}`) ?? fallback } catch { return fallback } }
function writePref(key: string, value: string) { try { localStorage.setItem(`nexus.files.${key}`, value) } catch { /* ignore */ } }
const view = ref<'list' | 'grid'>(readPref('view', 'list') === 'grid' ? 'grid' : 'list')
const showHidden = ref(readPref('hidden', '1') === '1')
const treeW = ref(Math.min(480, Math.max(180, Number(readPref('treeW', '260')) || 260)))
watch(view, (v) => writePref('view', v))
watch(showHidden, (v) => writePref('hidden', v ? '1' : '0'))

// ── Responsive flags ──
const narrow = ref(false)
const coarse = ref(false)
let mqNarrow: MediaQueryList | null = null
let mqCoarse: MediaQueryList | null = null
const syncMq = () => { narrow.value = !!mqNarrow?.matches; coarse.value = !!mqCoarse?.matches }
onMounted(() => {
  mqNarrow = window.matchMedia('(max-width: 860px)')
  mqCoarse = window.matchMedia('(pointer: coarse)')
  syncMq()
  mqNarrow.addEventListener('change', syncMq)
  mqCoarse.addEventListener('change', syncMq)
})
onBeforeUnmount(() => { mqNarrow?.removeEventListener('change', syncMq); mqCoarse?.removeEventListener('change', syncMq) })
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform)
const MOD = computed(() => (isMac ? '⌘' : t('files.mod_key')))

// ── Location ──
const q = (k: string) => { const v = route.query[k]; return typeof v === 'string' ? v : '' }
const path = computed(() => normalizePath(q('path') || '/'))
const openFile = computed(() => q('file') || '')
function go(p: string, file = '') {
  const query = { ...route.query, path: p === '/' ? undefined : p, file: file || undefined }
  void router.push({ path: route.path, query })
}
const parent = computed(() => (path.value === '/' ? null : parentPath(path.value)))
const fullPath = (name: string) => joinPath(path.value, name)
const scopeKey = computed(() => `${props.scope.environmentId}:${props.scope.serviceId ?? ''}`)

// ── Listing ──
const listing = ref<S['FileListing'] | null>(null)
const loading = ref(true)
const error = ref('')
const filter = ref('')
const sortKey = ref<SortKey>('name')
const sortDir = ref<SortDir>('asc')
const selected = ref<Set<string>>(new Set())
const anchor = ref<string | null>(null)
const cursor = ref<string | null>(null)
const listRef = useTemplateRef<{ focus: () => void }>('listRef')
let loadSeq = 0

async function load() {
  const seq = ++loadSeq
  loading.value = true
  error.value = ''
  try {
    const l = await filesApi.list(props.scope, path.value)
    if (seq === loadSeq) { listing.value = l; tree.seed(path.value, l.entries) }
  } catch (e) {
    if (seq !== loadSeq) return
    listing.value = null
    error.value = errorMessage(e)
  } finally { if (seq === loadSeq) loading.value = false }
}

// ── Tree ──
const tree = useFileTree(() => props.scope)
const treeRows = computed(() => flattenTree(tree.nodes, tree.expanded.value))
const showTreeDrawer = ref(false)
watch(path, (p) => void tree.reveal(p), { immediate: true })
function openFolder(p: string) { showTreeDrawer.value = false; go(p) }
/** Reload the list and the tree nodes of the given folders after something changed there. */
async function reload(dirs: string[] = [path.value]) { await Promise.all([load(), tree.refresh(dirs.filter((d) => normalizePath(d) !== path.value))]) }

watch([() => props.scope.environmentId, () => props.scope.serviceId], () => { tree.reset(); void tree.reveal(path.value); clipboard.value = null; tabs.value = openFile.value ? [openFile.value] : [] })

const entries = computed(() => listing.value?.entries ?? [])
const visible = computed(() => sortEntries(filterEntries(entries.value.filter((e) => showHidden.value || !e.name.startsWith('.')), filter.value), sortKey.value, sortDir.value))
const order = computed(() => visible.value.map((e) => e.name))
watch(entries, (list) => { selected.value = pruneSelection(selected.value, list.map((e) => e.name)) })
const selectedEntries = computed(() => visible.value.filter((e) => selected.value.has(e.name)))
const single = computed(() => (selectedEntries.value.length === 1 ? selectedEntries.value[0] : null))
const allSelected = computed(() => order.value.length > 0 && order.value.every((n) => selected.value.has(n)))
const someSelected = computed(() => selected.value.size > 0 && !allSelected.value)
const crumbs = computed(() => breadcrumbs(path.value))
const write = computed(() => props.canWrite && !viewOnly.value)
const hasSel = computed(() => selectedEntries.value.length > 0)
const extractTarget = computed(() => (single.value && isExtractable(single.value.name) ? single.value : null))
const selectionLabel = computed(() => single.value?.name ?? t('files.selected', { count: selectedEntries.value.length }))

function sortBy(k: SortKey) {
  if (sortKey.value === k) sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc'
  else { sortKey.value = k; sortDir.value = 'asc' }
}

// ── Selection ──
function pick(name: string, mods: { ctrl: boolean; shift: boolean }) {
  if (!name) { selected.value = new Set(); return }
  const r = clickSelection(order.value, selected.value, anchor.value, name, mods)
  selected.value = r.selected
  anchor.value = r.anchor
  cursor.value = name
}
function toggleOne(name: string) {
  selected.value = toggleSelection(selected.value, name)
  anchor.value = name
  cursor.value = name
}
function moveBy(delta: number, shift: boolean) {
  const target = moveCursor(order.value, cursor.value, delta)
  if (!target) return
  if (shift) selected.value = clickSelection(order.value, selected.value, anchor.value ?? cursor.value ?? target, target, { shift: true }).selected
  else { selected.value = new Set([target]); anchor.value = target }
  cursor.value = target
}

// ── Clipboard (copy / cut / paste inside the environment) ──
const clipboard = ref<{ scopeKey: string; mode: 'copy' | 'cut'; paths: string[] } | null>(null)
const cutNames = computed(() => new Set(clipboard.value?.mode === 'cut' && clipboard.value.scopeKey === scopeKey.value ? clipboard.value.paths.filter((p) => parentPath(p) === path.value).map(baseName) : []))
const canPaste = computed(() => write.value && !!clipboard.value && clipboard.value.scopeKey === scopeKey.value)
function setClipboard(mode: 'copy' | 'cut') {
  if (!hasSel.value) return
  clipboard.value = { scopeKey: scopeKey.value, mode, paths: selectedEntries.value.map((e) => fullPath(e.name)) }
  push(t(mode === 'copy' ? 'files.clip_copied' : 'files.clip_cut', { count: clipboard.value.paths.length }), 'info')
}

// ── Errors with retry ──
function fail(e: unknown, retry?: () => void) {
  push(errorMessage(e), 'danger', retry ? { label: t('files.retry'), run: retry } : undefined)
}

// ── Generic operation: immediate result or a plan that needs confirming ──
const busy = ref(false)
async function runOp(body: FileOpBody, doneText: string, title: string, dirs: string[] = []): Promise<boolean> {
  busy.value = true
  try {
    const r = await filesApi.op(props.scope, body)
    if (isPlan(r)) {
      confirmPlan({ title, initialPlan: r, request: filesApi.opRequest(props.scope, body), onDone: () => { push(doneText); void reload(dirs) } })
      return false
    }
    push(doneText)
    await reload(dirs)
    return true
  } catch (e) {
    fail(e, () => void runOp(body, doneText, title, dirs))
    return false
  } finally { busy.value = false }
}

// ── Inline editing: rename, new file, new folder ──
const editing = ref<Editing | null>(null)
let editSeq = 0
function startRename() {
  const e = single.value
  if (!e || !write.value) return
  editing.value = { kind: 'rename', name: e.name, error: '', n: ++editSeq }
}
function startNew(kind: 'file' | 'folder') {
  if (!write.value) return
  filter.value = ''
  editing.value = { kind, name: t(kind === 'file' ? 'files.new_file_default' : 'files.new_folder_default'), error: '', n: ++editSeq }
}
async function commitEdit(raw: string) {
  const ed = editing.value
  if (!ed) return
  const name = raw.trim()
  const reject = (msg: string) => { editing.value = { ...ed, name, error: msg, n: ++editSeq } }
  if (!isValidName(name)) return reject(t('files.err_name'))
  if (entries.value.some((e) => e.name === name && !(ed.kind === 'rename' && e.name === ed.name))) return reject(t('files.err_exists', { name }))
  editing.value = null
  if (ed.kind === 'folder') {
    try {
      await filesApi.op(props.scope, { op: 'mkdir', paths: [fullPath(name)] })
      push(t('files.done_mkdir'))
      selected.value = new Set([name]); cursor.value = name
      await reload()
    } catch (e) { fail(e) }
  } else if (ed.kind === 'file') {
    try {
      await filesApi.save(props.scope, fullPath(name), '', null)
      await reload()
      go(path.value, fullPath(name))
    } catch (e) { fail(e) }
  } else {
    // Optimistic: the row shows the new name at once; on failure the list is reloaded.
    const before = listing.value
    if (before) listing.value = { ...before, entries: before.entries.map((e) => (e.name === ed.name ? { ...e, name } : e)) }
    selected.value = new Set([name]); cursor.value = name; anchor.value = name
    try {
      await filesApi.op(props.scope, { op: 'move', paths: [fullPath(ed.name)], target: fullPath(name) })
      push(t('files.done_rename'))
      await reload()
    } catch (e) { listing.value = before; selected.value = new Set([ed.name]); cursor.value = ed.name; fail(e) }
  }
  listRef.value?.focus()
}
function cancelEdit() { editing.value = null; listRef.value?.focus() }

// ── Duplicate ──
async function duplicate() {
  const list = selectedEntries.value
  if (!list.length || !write.value) return
  const taken = new Set(entries.value.map((e) => e.name))
  busy.value = true
  let ok = 0
  try {
    for (const e of list) {
      const copyName = duplicateName(e.name, taken, t('files.copy_word'))
      taken.add(copyName)
      await filesApi.op(props.scope, { op: 'copy', paths: [fullPath(e.name)], target: fullPath(copyName) })
      ok++
    }
    push(t('files.done_duplicate', { count: ok }))
  } catch (e) { fail(e) } finally { busy.value = false }
  await reload()
}

// ── Paste ──
async function paste() {
  const cb = clipboard.value
  if (!cb || !canPaste.value) return
  const dest = path.value
  const here = (p: string) => parentPath(p) === dest
  busy.value = true
  try {
    if (cb.mode === 'cut') {
      const movable = cb.paths.filter((p) => !here(p) && canDropInto([p], dest))
      if (movable.length) await filesApi.op(props.scope, { op: 'move', paths: movable, target: dest })
      clipboard.value = null
      push(t('files.done_paste', { count: movable.length }))
    } else {
      const elsewhere = cb.paths.filter((p) => !here(p))
      if (elsewhere.length) await filesApi.op(props.scope, { op: 'copy', paths: elsewhere, target: dest })
      const taken = new Set(entries.value.map((e) => e.name))
      for (const p of cb.paths.filter(here)) {
        const n = duplicateName(baseName(p), taken, t('files.copy_word'))
        taken.add(n)
        await filesApi.op(props.scope, { op: 'copy', paths: [p], target: joinPath(dest, n) })
      }
      push(t('files.done_paste', { count: cb.paths.length }))
    }
  } catch (e) { fail(e, () => void paste()) } finally { busy.value = false }
  await reload(cb.paths.map(parentPath))
}

// ── Move / copy / extract to a chosen folder ──
const picker = ref<'move' | 'copy' | 'extract' | null>(null)
async function pickTarget(target: string) {
  const mode = picker.value
  picker.value = null
  if (!mode) return
  if (mode === 'extract') {
    if (extractTarget.value) await runOp({ op: 'extract', paths: [fullPath(extractTarget.value.name)], target }, t('files.done_extract'), t('files.extract'), [target])
    return
  }
  const paths = selectedEntries.value.map((e) => fullPath(e.name))
  await runOp({ op: mode, paths, target }, t(mode === 'move' ? 'files.done_move' : 'files.done_copy'), t(mode === 'move' ? 'files.move' : 'files.copy'), [target, ...paths.map(parentPath)])
  selected.value = new Set()
}
const pickerTitle = computed(() => (picker.value === 'extract' ? t('files.extract_title', { name: single.value?.name ?? '' }) : t(picker.value === 'move' ? 'files.move_title' : 'files.copy_title', { count: selectedEntries.value.length })))

// ── Drag and drop: move within the environment, upload from the desktop ──
const dragSources = ref<string[]>([])
const dropTarget = ref<string | null>(null)
const dragging = ref(false)
const dropName = computed(() => (dropTarget.value && parentPath(dropTarget.value) === path.value && dropTarget.value !== path.value ? baseName(dropTarget.value) : null))
function onDragStart(name: string, ev: DragEvent) {
  if (!selected.value.has(name)) { selected.value = new Set([name]); anchor.value = name; cursor.value = name }
  const paths = [...selected.value].map(fullPath)
  dragSources.value = paths
  ev.dataTransfer?.setData(DRAG_MIME, JSON.stringify(paths))
  ev.dataTransfer?.setData('text/plain', paths.join('\n'))
  if (ev.dataTransfer) ev.dataTransfer.effectAllowed = 'copyMove'
}
function onDragEnd() { dragSources.value = []; dropTarget.value = null; dragging.value = false }
function dragOverTarget(target: string, ev: DragEvent) {
  if (!write.value) return
  const dt = ev.dataTransfer
  if (isDesktopDrag(dt?.types)) { ev.preventDefault(); dropTarget.value = target; if (dt) dt.dropEffect = 'copy'; return }
  if (dragSources.value.length && canDropInto(dragSources.value, target)) {
    ev.preventDefault()
    dropTarget.value = target
    if (dt) dt.dropEffect = ev.ctrlKey || ev.altKey ? 'copy' : 'move'
  }
}
function dragLeaveTarget(target: string) { if (dropTarget.value === target) dropTarget.value = null }
async function dropOnTarget(target: string, ev: DragEvent) {
  ev.preventDefault()
  dropTarget.value = null
  dragging.value = false
  if (!write.value) return
  const files = [...(ev.dataTransfer?.files ?? [])]
  if (isDesktopDrag(ev.dataTransfer?.types) && files.length) { await startUpload(files, target); return }
  const sources = dragSources.value
  dragSources.value = []
  if (!sources.length || !canDropInto(sources, target)) return
  const copy = ev.ctrlKey || ev.altKey
  // Optimistic: moved entries leave the list at once; failure restores it.
  const before = listing.value
  const names = new Set(sources.filter((s) => parentPath(s) === path.value).map(baseName))
  if (!copy && before) listing.value = { ...before, entries: before.entries.filter((e) => !names.has(e.name)) }
  selected.value = new Set()
  try {
    await filesApi.op(props.scope, { op: copy ? 'copy' : 'move', paths: sources, target })
    push(t(copy ? 'files.done_copy' : 'files.done_move'))
  } catch (e) { listing.value = before; fail(e) }
  await reload([target, ...sources.map(parentPath)])
}
function onListDragOver(ev: DragEvent) {
  if (write.value && isDesktopDrag(ev.dataTransfer?.types)) { ev.preventDefault(); dragging.value = true; if (ev.dataTransfer) ev.dataTransfer.dropEffect = 'copy' }
}
function onListDragLeave(ev: DragEvent) {
  const el = ev.currentTarget as HTMLElement
  if (!ev.relatedTarget || !el.contains(ev.relatedTarget as Node)) { dragging.value = false; dropTarget.value = null }
}

// ── Upload with a queue (progress, cancel) ──
const fileInput = useTemplateRef<HTMLInputElement>('fileInput')
const askOverwrite = ref<{ files: File[]; dir: string } | null>(null)
const uploads = ref<UploadItem[]>([])
interface UploadJob { item: UploadItem; file: File; dir: string; overwrite: boolean; existing: FileEntry | undefined }
const queue: UploadJob[] = []
const aborters = new Map<number, AbortController>()
let uploadId = 1
let pumping = false
const uploading = computed(() => uploads.value.some((u) => u.state === 'queued' || u.state === 'running'))

function onPick(ev: Event) {
  const input = ev.target as HTMLInputElement
  const files = [...(input.files ?? [])]
  input.value = ''
  if (files.length) void startUpload(files, path.value)
}
async function startUpload(files: File[], dir: string) {
  if (!write.value) return
  if (dir === path.value) {
    const existing = new Set(entries.value.filter((e) => e.type === 'file').map((e) => e.name))
    if (files.some((f) => existing.has(f.name))) { askOverwrite.value = { files, dir }; return }
  }
  enqueue(files, dir, false)
}
function enqueue(files: File[], dir: string, overwrite: boolean) {
  askOverwrite.value = null
  const byName = new Map(dir === path.value ? entries.value.map((e) => [e.name, e]) : [])
  if (!uploading.value) uploads.value = []
  for (const file of files) {
    const existing = byName.get(file.name)
    if (existing && !overwrite) continue
    const item: UploadItem = { id: uploadId++, name: file.name, size: file.size, progress: 0, state: 'queued', error: '' }
    uploads.value.push(item)
    queue.push({ item, file, dir, overwrite, existing })
  }
  void pump()
}
async function pump() {
  if (pumping) return
  pumping = true
  let ok = 0
  try {
    while (queue.length) {
      const job = queue.shift() as UploadJob
      const item = uploads.value.find((u) => u.id === job.item.id)
      if (!item || item.state === 'cancelled') continue
      if (await runUpload(job, item)) ok++
    }
  } finally { pumping = false }
  if (ok > 0) { push(t('files.done_upload', { count: ok })); await reload() }
}
async function runUpload(job: UploadJob, item: UploadItem): Promise<boolean> {
  const ctrl = new AbortController()
  aborters.set(item.id, ctrl)
  item.state = 'running'
  try {
    // Big files are never read into memory: they go to the stream relay as they are (the server decides about the limit).
    const big = job.file.size > TEXT_UPLOAD_LIMIT
    const bytes = big ? undefined : new Uint8Array(await job.file.arrayBuffer())
    const kind = big ? 'binary' : classifyUpload(job.file, bytes)
    if (kind === 'text' && bytes) {
      await filesApi.save(props.scope, joinPath(job.dir, job.file.name), new TextDecoder().decode(bytes), job.existing?.mtime ?? null)
      item.progress = 1
    } else {
      await filesApi.uploadTracked(props.scope, job.dir, job.file, job.overwrite, (f) => { item.progress = f }, ctrl.signal)
    }
    item.state = 'done'
    return true
  } catch (e) {
    if (e instanceof DOMException && e.name === 'AbortError') { item.state = 'cancelled'; return false }
    const status = e instanceof ApiError ? e.problem.status : 0
    item.state = 'error'
    item.error = status === 404 || status === 405 || status === 415 || status === 501 ? t('files.upload_binary_short') : errorMessage(e)
    return false
  } finally { aborters.delete(item.id) }
}
function cancelUpload(id: number) {
  const item = uploads.value.find((u) => u.id === id)
  if (!item) return
  if (item.state === 'queued') item.state = 'cancelled'
  else aborters.get(id)?.abort()
}
function cancelAllUploads() { for (const u of uploads.value) cancelUpload(u.id) }

// ── Download (a single item, or several as a zip made in the current folder) ──
async function downloadPath(fullp: string, name: string, isFile: boolean) {
  try { window.location.assign((await filesApi.download(props.scope, fullp)).url); return } catch (err) {
    // No stream relay (development stack): text files up to 5 MiB are handed over from the content endpoint.
    if (isFile) {
      try {
        const f = await filesApi.read(props.scope, fullp)
        if (f.content != null) {
          const url = URL.createObjectURL(new Blob([f.content], { type: 'text/plain;charset=utf-8' }))
          const a = document.createElement('a')
          a.href = url
          a.download = name
          a.click()
          setTimeout(() => URL.revokeObjectURL(url), 10_000)
          return
        }
      } catch { /* fall through to the original error */ }
    }
    fail(err, () => void downloadPath(fullp, name, isFile))
  }
}
async function downloadSelection() {
  const list = selectedEntries.value
  if (list.length === 1) { await downloadPath(fullPath(list[0].name), list[0].name, list[0].type === 'file'); return }
  if (!list.length) return
  const name = duplicateName(`${baseName(path.value) || t('files.archive_base')}.zip`, entries.value.map((e) => e.name), t('files.selection_word'))
  const ok = await runOp({ op: 'compress', paths: list.map((e) => fullPath(e.name)), target: fullPath(name) }, t('files.done_download_archive', { name }), t('files.compress'))
  if (ok) await downloadPath(fullPath(name), name, true)
}

// ── Compress ──
const compressDlg = ref<{ name: string; format: 'zip' | 'tar.gz'; error: string; busy: boolean } | null>(null)
function askCompress() {
  const base = single.value ? splitBase(single.value.name) : baseName(path.value) || t('files.archive_base')
  compressDlg.value = { name: base, format: 'zip', error: '', busy: false }
}
const splitBase = (n: string) => n.replace(/\.[^.]+$/, '') || n
async function submitCompress() {
  const d = compressDlg.value
  if (!d) return
  const base = d.name.trim().replace(/\.(zip|tar\.gz)$/i, '')
  if (!isValidName(base)) { d.error = t('files.err_name'); return }
  d.busy = true
  d.error = ''
  try {
    const r = await filesApi.op(props.scope, { op: 'compress', paths: selectedEntries.value.map((e) => fullPath(e.name)), target: fullPath(`${base}.${d.format}`) })
    if (isPlan(r)) { d.error = t('files.err_unexpected_plan'); return }
    push(t('files.done_compress'))
    compressDlg.value = null
    await reload()
  } catch (e) { d.error = errorMessage(e) } finally { if (compressDlg.value) compressDlg.value.busy = false }
}

// ── Permissions ──
const chmod = ref<{ error: string; busy: boolean } | null>(null)
async function applyChmod(mode: string, recursive: boolean) {
  if (!chmod.value) return
  chmod.value.busy = true
  chmod.value.error = ''
  try {
    await filesApi.op(props.scope, { op: 'chmod', paths: selectedEntries.value.map((e) => fullPath(e.name)), mode, recursive })
    push(t('files.done_chmod'))
    chmod.value = null
    await reload()
  } catch (e) { if (chmod.value) chmod.value.error = errorMessage(e) } finally { if (chmod.value) chmod.value.busy = false }
}

// ── Delete: one file = simple confirmation; folders or several = plan, then confirm (recoverable via backups) ──
const delSingle = ref<FileEntry | null>(null)
function askDelete() {
  const list = selectedEntries.value
  if (!list.length || !write.value) return
  if (deleteNeedsPlan(list)) {
    confirmPlan({
      title: t('files.delete_title', { count: list.length }),
      request: filesApi.opRequest(props.scope, { op: 'delete', paths: list.map((e) => fullPath(e.name)), recursive: true }),
      onDone: () => { push(t('files.done_delete')); selected.value = new Set(); void reload() },
    })
  } else delSingle.value = list[0]
}

// ── Extract / open / preview ──
const extractHere = () => extractTarget.value && runOp({ op: 'extract', paths: [fullPath(extractTarget.value.name)], target: path.value }, t('files.done_extract'), t('files.extract'))
const preview = ref<string | null>(null)
const archiveDlg = ref<FileEntry | null>(null)
const propsOpen = ref(false)
function openEntry(e: FileEntry) {
  if (e.type === 'dir') { go(fullPath(e.name)); return }
  if (e.type !== 'file') return
  if (isImageName(e.name) && !/\.svg$/i.test(e.name)) preview.value = fullPath(e.name)
  else if (editability(e, 1024 * 1024) === 'binary') { selected.value = new Set([e.name]); archiveDlg.value = e }
  else go(path.value, fullPath(e.name))
}

// ── Context menu / actions ──
type MenuKind = 'ctx' | 'new'
const menu = ref<{ x: number; y: number; sheet: boolean; kind: MenuKind } | null>(null)
function openMenu(e: FileEntry | null, x: number, y: number, kind: MenuKind = 'ctx', forceSheet = false) {
  if (kind === 'ctx') {
    if (e && !selected.value.has(e.name)) { selected.value = new Set([e.name]); anchor.value = e.name; cursor.value = e.name }
    else if (!e && !forceSheet) selected.value = new Set()
  }
  menu.value = { x, y, sheet: narrow.value || forceSheet, kind }
}
function openMenuAt(ev: Event, kind: MenuKind, forceSheet = false) {
  const r = (ev.currentTarget as HTMLElement).getBoundingClientRect()
  openMenu(null, r.left, r.bottom + 4, kind, forceSheet)
}
const menuItems = computed<MenuItem[]>(() => {
  const w = write.value
  const sel = selectedEntries.value
  const one = single.value
  const newItems: MenuItem[] = [
    { id: 'newFile', label: t('files.new_file'), icon: FilePlus, shortcut: `${MOD.value}N`, disabled: !w },
    { id: 'newFolder', label: t('files.new_folder'), icon: FolderPlus, shortcut: `${MOD.value}⇧N`, disabled: !w },
  ]
  if (menu.value?.kind === 'new') return newItems
  if (!sel.length) {
    return [
      ...newItems,
      { id: 'upload', label: t('files.upload'), icon: Upload, disabled: !w },
      { id: 'paste', label: t('files.paste'), icon: ClipboardPaste, shortcut: `${MOD.value}V`, disabled: !canPaste.value, separatorBefore: true },
      { id: 'refresh', label: t('files.reload'), icon: RefreshCw, shortcut: 'F5', separatorBefore: true },
      { id: 'properties', label: t('files.properties'), icon: Info },
    ]
  }
  const items: MenuItem[] = []
  if (one) items.push({ id: 'open', label: t(one.type === 'dir' ? 'files.open_folder' : 'files.open'), icon: one.type === 'dir' ? FolderOpen : File, shortcut: '↵', disabled: one.type === 'symlink' })
  items.push({ id: 'download', label: t('files.download'), icon: Download, separatorBefore: !!one })
  if (one && extractTarget.value) {
    items.push({ id: 'extractHere', label: t('files.extract_here'), icon: PackageOpen, disabled: !w })
    items.push({ id: 'extractTo', label: t('files.extract_to'), icon: PackageOpen, disabled: !w })
  }
  items.push(
    { id: 'clipCopy', label: t('files.clip_copy'), icon: Copy, shortcut: `${MOD.value}C`, separatorBefore: true },
    { id: 'cut', label: t('files.cut'), icon: Scissors, shortcut: `${MOD.value}X`, disabled: !w },
    { id: 'paste', label: t('files.paste'), icon: ClipboardPaste, shortcut: `${MOD.value}V`, disabled: !canPaste.value },
    { id: 'duplicate', label: t('files.duplicate'), icon: CopyPlus, shortcut: `${MOD.value}D`, disabled: !w },
    { id: 'moveTo', label: t('files.move_to'), icon: FolderInput, disabled: !w, separatorBefore: true },
    { id: 'copyTo', label: t('files.copy_to'), icon: Copy, disabled: !w },
  )
  if (one) items.push({ id: 'rename', label: t('files.rename'), icon: Pencil, shortcut: 'F2', disabled: !w })
  items.push(
    { id: 'chmod', label: t('files.chmod'), icon: Lock, disabled: !w },
    { id: 'compress', label: t('files.compress'), icon: Archive, disabled: !w },
    { id: 'properties', label: t('files.properties'), icon: Info, separatorBefore: true },
    { id: 'delete', label: t('files.delete'), icon: Trash2, shortcut: t('files.key_delete'), danger: true, disabled: !w, separatorBefore: true },
  )
  return items
})

function act(id: string) {
  switch (id) {
    case 'open': if (single.value) openEntry(single.value); break
    case 'newFile': startNew('file'); break
    case 'newFolder': startNew('folder'); break
    case 'upload': fileInput.value?.click(); break
    case 'download': void downloadSelection(); break
    case 'rename': startRename(); break
    case 'duplicate': void duplicate(); break
    case 'clipCopy': setClipboard('copy'); break
    case 'cut': if (write.value) setClipboard('cut'); break
    case 'paste': void paste(); break
    case 'moveTo': if (hasSel.value) picker.value = 'move'; break
    case 'copyTo': if (hasSel.value) picker.value = 'copy'; break
    case 'chmod': if (hasSel.value) chmod.value = { error: '', busy: false }; break
    case 'compress': if (hasSel.value) askCompress(); break
    case 'extractHere': void extractHere(); break
    case 'extractTo': if (extractTarget.value) picker.value = 'extract'; break
    case 'delete': askDelete(); break
    case 'properties': propsOpen.value = true; break
    case 'refresh': void reload(); break
  }
}
function onShortcut(a: ShortcutAction) {
  switch (a) {
    case 'open': if (single.value) openEntry(single.value); break
    case 'rename': startRename(); break
    case 'delete': askDelete(); break
    case 'copy': setClipboard('copy'); break
    case 'cut': if (write.value) setClipboard('cut'); break
    case 'paste': void paste(); break
    case 'duplicate': void duplicate(); break
    case 'selectAll': selected.value = toggleAll(order.value, new Set()); break
    case 'up': if (parent.value !== null) go(parent.value); break
    case 'clear': selected.value = new Set(); menu.value = null; break
    case 'newFile': startNew('file'); break
    case 'newFolder': startNew('folder'); break
    case 'refresh': void reload(); break
  }
}
const propsEntries = computed(() => selectedEntries.value)

// ── Path bar (clickable crumbs, or type a path) ──
const pathEdit = ref<string | null>(null)
const crumbsEl = useTemplateRef<HTMLElement>('crumbsEl')
// Long paths scroll inside the bar: keep the current folder (the end) in view.
watch([path, narrow], async () => { await nextTick(); if (crumbsEl.value) crumbsEl.value.scrollLeft = crumbsEl.value.scrollWidth }, { flush: 'post', immediate: true })
const pathInput = useTemplateRef<HTMLInputElement>('pathInput')
async function startPathEdit() {
  pathEdit.value = path.value
  await nextTick()
  pathInput.value?.focus()
  pathInput.value?.select()
}
function commitPath() {
  const v = pathEdit.value
  pathEdit.value = null
  if (v === null) return
  const p = normalizePath(v)
  if (p !== path.value) go(p)
}

// ── Splitter (tree width) ──
function onSplitDown(ev: PointerEvent) {
  const el = ev.currentTarget as HTMLElement
  el.setPointerCapture(ev.pointerId)
  const startX = ev.clientX
  const startW = treeW.value
  const move = (e: PointerEvent) => { treeW.value = Math.min(480, Math.max(180, startW + e.clientX - startX)) }
  const up = () => { el.removeEventListener('pointermove', move); el.removeEventListener('pointerup', up); writePref('treeW', String(treeW.value)) }
  el.addEventListener('pointermove', move)
  el.addEventListener('pointerup', up)
}
function onSplitKey(ev: KeyboardEvent) {
  if (ev.key !== 'ArrowLeft' && ev.key !== 'ArrowRight') return
  ev.preventDefault()
  treeW.value = Math.min(480, Math.max(180, treeW.value + (ev.key === 'ArrowRight' ? 16 : -16)))
  writePref('treeW', String(treeW.value))
}

// ── Editor tabs: every open file keeps its own pane (and unsaved changes); closing a dirty tab asks first ──
const tabs = ref<string[]>([])
const dirty = ref<Record<string, boolean>>({})
watch(openFile, (f) => { if (f && !tabs.value.includes(f)) tabs.value.push(f) }, { immediate: true })
function closeTab(f: string) {
  if (dirty.value[f] && !window.confirm(t('files.unsaved_confirm'))) return
  tabs.value = tabs.value.filter((x) => x !== f)
  delete dirty.value[f]
  if (f !== openFile.value) return
  const next = tabs.value[tabs.value.length - 1]
  go(path.value, next ?? '')
}

// ── Search in subfolders (names): walks the tree below the current folder, bounded ──
const deep = ref<{ term: string; busy: boolean; hits: { path: string; type: string }[]; capped: boolean } | null>(null)
async function searchDeep() {
  const term = filter.value.trim().toLowerCase()
  if (!term) { push(t('files.search_need_term'), 'info'); return }
  deep.value = { term, busy: true, hits: [], capped: false }
  const queueDirs = [path.value]
  let walked = 0
  while (queueDirs.length && deep.value) {
    if (walked++ >= 150 || deep.value.hits.length >= 200) { deep.value.capped = true; break }
    const dir = queueDirs.shift() as string
    try {
      for (const e of (await filesApi.list(props.scope, dir)).entries) {
        const full = joinPath(dir, e.name)
        if (e.name.toLowerCase().includes(term)) deep.value.hits.push({ path: full, type: e.type })
        if (e.type === 'dir') queueDirs.push(full)
      }
    } catch { /* unreadable folder: skip */ }
  }
  if (deep.value) deep.value.busy = false
}
function openHit(h: { path: string; type: string }) {
  deep.value = null
  if (h.type === 'dir') go(h.path)
  else go(parentPath(h.path), h.path)
}

watch([path, () => props.scope.environmentId, () => props.scope.serviceId], () => {
  selected.value = new Set(); cursor.value = null; anchor.value = null; filter.value = ''; editing.value = null; pathEdit.value = null
  void load()
}, { immediate: true }) // declared last: it touches state defined above

const statusText = computed(() => {
  const parts = [t('files.status_items', { count: visible.value.length })]
  if (selected.value.size) parts.push(`${t('files.selected', { count: selected.value.size })}${totalSize(selectedEntries.value) ? ` (${formatBytes(totalSize(selectedEntries.value))})` : ''}`)
  if (clipboard.value && clipboard.value.scopeKey === scopeKey.value) parts.push(t(clipboard.value.mode === 'copy' ? 'files.clip_copied' : 'files.clip_cut', { count: clipboard.value.paths.length }))
  return parts.join(' · ')
})
</script>

<template>
  <div class="fm">
    <p v-if="listing?.ephemeral" class="banner warn" role="status"><AlertTriangle :size="18" aria-hidden="true" /> {{ t('files.ephemeral_banner') }}</p>

    <div class="panel" :class="{ narrow }">
      <aside v-if="!narrow" class="side" :style="{ width: `${treeW}px` }" :aria-label="t('files.tree')">
        <header class="side-h"><FolderTree :size="15" aria-hidden="true" /> {{ t('files.explorer') }}</header>
        <div class="side-b">
          <FileTree :rows="treeRows" :current="path" :drop-target="dropTarget" @open="openFolder" @toggle="tree.toggle" @retry="tree.load($event, true)" @dragover="dragOverTarget" @dragleave="dragLeaveTarget" @drop="dropOnTarget" />
        </div>
      </aside>
      <div v-if="!narrow" class="split" role="separator" aria-orientation="vertical" tabindex="0" :aria-valuenow="treeW" aria-valuemin="180" aria-valuemax="480" :aria-label="t('files.resize_tree')" @pointerdown.prevent="onSplitDown" @keydown="onSplitKey" />
      <Drawer v-if="narrow && showTreeDrawer" :title="t('files.explorer')" @close="showTreeDrawer = false">
        <FileTree :rows="treeRows" :current="path" :drop-target="dropTarget" @open="openFolder" @toggle="tree.toggle" @retry="tree.load($event, true)" @dragover="dragOverTarget" @dragleave="dragLeaveTarget" @drop="dropOnTarget" />
      </Drawer>

      <section class="fmain">
        <div class="tabs" role="tablist" :aria-label="t('files.open_files')">
          <button type="button" role="tab" class="tab" :class="{ on: !openFile }" :aria-selected="!openFile" @click="go(path)"><Folder :size="14" aria-hidden="true" /> {{ t('files.tab_files') }}</button>
          <span v-for="f in tabs" :key="f" class="tab" :class="{ on: f === openFile }">
            <button type="button" role="tab" class="tabbtn" :aria-selected="f === openFile" :title="f" @click="go(path, f)"><FileIcon :entry="{ name: baseName(f), type: 'file' }" :size="14" />{{ baseName(f) }}<span v-if="dirty[f]" class="dot" :title="t('files.unsaved')" /></button>
            <button type="button" class="x" :aria-label="t('files.close_tab', { name: baseName(f) })" @click="closeTab(f)"><X :size="13" aria-hidden="true" /></button>
          </span>
        </div>

        <FileEditorPane v-for="f in tabs" v-show="f === openFile" :key="f" :scope="scope" :path="f" :can-write="write" @close="go(path)" @saved="reload" @dirty="dirty[f] = $event" />

        <div v-show="!openFile" class="area" @dragover="onListDragOver" @dragleave="onListDragLeave" @drop="dropOnTarget(path, $event)" @dragend="onDragEnd">
          <div class="bar">
            <Button v-if="narrow" size="s" variant="ghost" :icon="FolderTree" :aria-label="t('files.show_tree')" @click="showTreeDrawer = true" />
            <Button size="s" variant="ghost" :icon="ArrowUp" :disabled="parent === null" :aria-label="t('files.up')" :title="t('files.up')" @click="parent !== null && go(parent)" />
            <form v-if="pathEdit !== null" class="pathform" @submit.prevent="commitPath">
              <input ref="pathInput" v-model="pathEdit" class="control pathin" type="text" spellcheck="false" autocomplete="off" :aria-label="t('files.path')" @keydown.esc.prevent="pathEdit = null" @blur="commitPath" />
            </form>
            <nav v-else ref="crumbsEl" class="crumbs" :aria-label="t('files.path')" :title="t('files.edit_path')" @click.self="startPathEdit" @dblclick="startPathEdit">
              <template v-for="(c, i) in crumbs" :key="c.path">
                <ChevronRight v-if="i > 0" :size="13" class="sep" aria-hidden="true" />
                <button type="button" class="crumb" :aria-current="i === crumbs.length - 1 ? 'location' : undefined" @click="go(c.path)">
                  <HardDrive v-if="c.root" :size="14" aria-hidden="true" /><span>{{ c.root ? t('files.root') : c.name }}</span>
                </button>
              </template>
            </nav>
            <Button v-if="pathEdit === null" size="s" variant="ghost" :icon="Pencil" :aria-label="t('files.edit_path')" :title="t('files.edit_path')" @click="startPathEdit" />
            <Button size="s" variant="ghost" :icon="RefreshCw" :busy="loading" :aria-label="t('files.reload')" :title="`${t('files.reload')} (F5)`" @click="reload()" />
          </div>

          <div class="tools" role="toolbar" :aria-label="t('files.toolbar')">
            <template v-if="!narrow">
              <Button v-if="write" size="s" variant="primary" :icon="Plus" :aria-haspopup="'menu'" @click="openMenuAt($event, 'new')">{{ t('files.new_menu') }}</Button>
              <Button v-if="write" size="s" :icon="Upload" :busy="uploading" @click="fileInput?.click()">{{ t('files.upload') }}</Button>
              <span class="vsep" aria-hidden="true" />
              <button type="button" class="tb" :disabled="!hasSel" :title="t('files.download')" :aria-label="t('files.download')" @click="downloadSelection"><Download :size="16" aria-hidden="true" /></button>
              <template v-if="write">
                <button type="button" class="tb" :disabled="!single" :title="`${t('files.rename')} (F2)`" :aria-label="t('files.rename')" @click="startRename"><Pencil :size="16" aria-hidden="true" /></button>
                <button type="button" class="tb" :disabled="!hasSel" :title="`${t('files.duplicate')} (${MOD}D)`" :aria-label="t('files.duplicate')" @click="duplicate"><CopyPlus :size="16" aria-hidden="true" /></button>
                <button type="button" class="tb" :disabled="!hasSel" :title="t('files.move_to')" :aria-label="t('files.move')" @click="picker = 'move'"><FolderInput :size="16" aria-hidden="true" /></button>
                <button type="button" class="tb" :disabled="!hasSel" :title="t('files.copy_to')" :aria-label="t('files.copy')" @click="picker = 'copy'"><Copy :size="16" aria-hidden="true" /></button>
                <button type="button" class="tb" :disabled="!hasSel" :title="t('files.chmod')" :aria-label="t('files.chmod_short')" @click="act('chmod')"><Lock :size="16" aria-hidden="true" /></button>
                <button v-if="extractTarget" type="button" class="tb" :title="t('files.extract_here')" :aria-label="t('files.extract')" @click="extractHere"><PackageOpen :size="16" aria-hidden="true" /></button>
                <button v-else type="button" class="tb" :disabled="!hasSel" :title="t('files.compress')" :aria-label="t('files.compress')" @click="askCompress"><Archive :size="16" aria-hidden="true" /></button>
                <button type="button" class="tb del" :disabled="!hasSel" :title="`${t('files.delete')} (${t('files.key_delete')})`" :aria-label="t('files.delete')" @click="askDelete"><Trash2 :size="16" aria-hidden="true" /></button>
              </template>
              <button type="button" class="tb" :title="t('files.properties')" :aria-label="t('files.properties')" @click="propsOpen = true"><Info :size="16" aria-hidden="true" /></button>
            </template>
            <template v-else>
              <Button v-if="write" size="s" variant="primary" :icon="Plus" @click="openMenuAt($event, 'new')">{{ t('files.new_menu') }}</Button>
              <Button v-if="write" size="s" :icon="Upload" :busy="uploading" @click="fileInput?.click()">{{ t('files.upload') }}</Button>
              <Button size="s" :icon="EllipsisVertical" @click="openMenuAt($event, 'ctx', true)">{{ hasSel ? t('files.actions_n', { count: selected.size }) : t('files.actions') }}</Button>
            </template>
            <input ref="fileInput" type="file" multiple class="sr-only" tabindex="-1" :aria-label="t('files.upload')" @change="onPick" />
            <span class="grow" />
            <label class="filter">
              <Search :size="14" aria-hidden="true" />
              <input v-model="filter" type="search" class="control" :placeholder="t('files.filter')" :aria-label="t('files.filter')" @keydown.enter.prevent="searchDeep" />
            </label>
            <button v-if="!narrow" type="button" class="tb" :disabled="!filter.trim()" :title="t('files.search_deep_hint')" :aria-label="t('files.search_deep')" @click="searchDeep"><FolderTree :size="16" aria-hidden="true" /></button>
            <button type="button" class="tb" :aria-pressed="showHidden" :aria-label="t(showHidden ? 'files.hide_hidden' : 'files.show_hidden')" :title="t(showHidden ? 'files.hide_hidden' : 'files.show_hidden')" @click="showHidden = !showHidden"><component :is="showHidden ? Eye : EyeOff" :size="16" aria-hidden="true" /></button>
            <div class="seg" role="group" :aria-label="t('files.view')">
              <button type="button" :aria-pressed="view === 'list'" :aria-label="t('files.view_list')" :title="t('files.view_list')" @click="view = 'list'"><List :size="15" aria-hidden="true" /></button>
              <button type="button" :aria-pressed="view === 'grid'" :aria-label="t('files.view_grid')" :title="t('files.view_grid')" @click="view = 'grid'"><LayoutGrid :size="15" aria-hidden="true" /></button>
            </div>
          </div>

          <div class="body" :class="{ drop: dragging && !dropName }">
            <div v-if="error" class="errbox" role="alert">
              <AlertTriangle :size="20" aria-hidden="true" />
              <p>{{ error }}</p>
              <Button size="s" :icon="RotateCw" @click="reload()">{{ t('files.retry') }}</Button>
            </div>
            <div v-else-if="loading && !listing" class="skel" aria-busy="true"><Skeleton :lines="9" height="1.6rem" /></div>
            <template v-else-if="listing">
              <FileList
                ref="listRef" :entries="visible" :view="view" :selected="selected" :cursor="cursor" :sort-key="sortKey" :sort-dir="sortDir" :editing="editing" :cut="cutNames"
                :drop-target="dropName" :can-write="write" :coarse="coarse" :all-selected="allSelected" :some-selected="someSelected"
                @sort="sortBy" @pick="pick" @toggle="toggleOne" @toggle-all="selected = toggleAll(order, selected)" @open="openEntry" @menu="(e, x, y) => openMenu(e, x, y)" @commit="commitEdit" @cancel="cancelEdit"
                @shortcut="onShortcut" @move="moveBy" @dragstart="onDragStart" @dragover="(n, ev) => n && dragOverTarget(fullPath(n), ev)" @dragleave="(n) => n && dragLeaveTarget(fullPath(n))" @drop="(n, ev) => n && dropOnTarget(fullPath(n), ev)"
              >
              <EmptyState v-if="entries.length === 0 && !editing" :icon="Folder" :title="t('files.empty_title')" :text="write ? t('files.empty_text_write') : t('files.empty_text')">
                <Button v-if="write" variant="primary" :icon="Upload" @click="fileInput?.click()">{{ t('files.upload') }}</Button>
                <Button v-if="write" :icon="FolderPlus" @click="startNew('folder')">{{ t('files.new_folder') }}</Button>
              </EmptyState>
              <p v-else-if="visible.length === 0 && !editing" class="muted pad">{{ t('files.no_match') }}</p>
            </FileList>
            </template>
            <div v-if="dragging" class="dropmsg" aria-hidden="true"><Upload :size="16" /> {{ t('files.drop_here') }}</div>
          </div>

          <footer class="status" aria-live="polite">
            <span>{{ statusText }}</span>
            <span v-if="listing?.truncated" class="warnc">{{ t('files.truncated') }}</span>
            <span class="grow" />
            <span class="muted hint">{{ t('files.shortcuts_hint') }}</span>
          </footer>
        </div>
      </section>
    </div>

    <FileContextMenu v-if="menu" :items="menuItems" :x="menu.x" :y="menu.y" :sheet="menu.sheet" :title="menu.kind === 'ctx' && hasSel ? selectionLabel : undefined" @close="menu = null; listRef?.focus()" @select="act" />
    <UploadQueue v-if="uploads.length" :items="uploads" @cancel="cancelUpload" @cancel-all="cancelAllUploads" @dismiss="uploads = []" />

    <FormDialog v-if="compressDlg" :title="t('files.compress_title', { count: selectedEntries.length })" :busy="compressDlg.busy" :error="compressDlg.error" :submit-label="t('files.compress')" @close="compressDlg = null" @submit="submitCompress">
      <TextField v-model="compressDlg.name" :label="t('files.name_label_compress')" required :hint="t('files.compress_hint')" :example="t('files.name_example_compress')" autocomplete="off" />
      <fieldset class="fmt">
        <legend>{{ t('files.compress_format') }}</legend>
        <label><input v-model="compressDlg.format" type="radio" value="zip" /> {{ t('files.format_zip') }}</label>
        <label><input v-model="compressDlg.format" type="radio" value="tar.gz" /> {{ t('files.format_targz') }}</label>
      </fieldset>
    </FormDialog>

    <FolderPickerDialog v-if="picker" :scope="scope" :title="pickerTitle" :confirm-label="t('files.pick')" :start="path" :exclude="picker === 'extract' ? [] : selectedEntries.filter((e) => e.type === 'dir').map((e) => fullPath(e.name))" @close="picker = null" @pick="pickTarget" />

    <ChmodDialog v-if="chmod" :title="t('files.chmod_title', { count: selectedEntries.length })" :mode="single?.mode ?? selectedEntries[0]?.mode ?? '0644'" :folders="selectedEntries.some((e) => e.type === 'dir')" :busy="chmod.busy" :error="chmod.error" @close="chmod = null" @submit="applyChmod" />

    <ConfirmDialog v-if="delSingle" :title="t('files.delete_title', { count: 1 })" :text="t('files.delete_text_one', { name: delSingle.name })" :confirm-label="t('files.delete')" danger :action="() => filesApi.op(scope, { op: 'delete', paths: [fullPath(delSingle!.name)] })" @close="delSingle = null" @done="delSingle = null; selected = new Set(); push(t('files.done_delete')); reload()" />

    <FilePropertiesPanel v-if="propsOpen" :entries="propsEntries" :paths="propsEntries.map((e) => fullPath(e.name))" :folder-path="path" :folder-label="path === '/' ? t('files.root') : baseName(path)" @close="propsOpen = false" />
    <FilePreviewDialog v-if="preview" :scope="scope" :path="preview" @close="preview = null" @download="downloadPath(preview!, baseName(preview!), true)" />

    <Dialog v-if="archiveDlg" :title="archiveDlg.name" @close="archiveDlg = null">
      <p>{{ t(isExtractable(archiveDlg.name) ? 'files.archive_text' : 'files.binary_text') }}</p>
      <template #footer>
        <Button variant="ghost" @click="archiveDlg = null">{{ t('common.close') }}</Button>
        <Button :icon="Download" @click="downloadPath(fullPath(archiveDlg.name), archiveDlg.name, true); archiveDlg = null">{{ t('files.download') }}</Button>
        <template v-if="write && isExtractable(archiveDlg.name)">
          <Button :icon="PackageOpen" @click="archiveDlg = null; picker = 'extract'">{{ t('files.extract_to') }}</Button>
          <Button variant="primary" :icon="PackageOpen" @click="archiveDlg = null; extractHere()">{{ t('files.extract_here') }}</Button>
        </template>
      </template>
    </Dialog>

    <Dialog v-if="deep" :title="t('files.search_deep_title', { term: deep.term })" @close="deep = null">
      <p v-if="deep.busy" class="muted" role="status">{{ t('files.search_running') }}</p>
      <p v-else-if="deep.hits.length === 0" class="muted">{{ t('files.search_none') }}</p>
      <ul v-else class="plain hits">
        <li v-for="h in deep.hits" :key="h.path"><button type="button" class="hit" @click="openHit(h)"><FileIcon :entry="{ name: baseName(h.path), type: h.type as 'file' | 'dir' }" :size="16" /><span class="mono">{{ h.path }}</span></button></li>
      </ul>
      <p v-if="deep.capped" class="muted small">{{ t('files.search_capped') }}</p>
    </Dialog>

    <Dialog v-if="askOverwrite" :title="t('files.overwrite_title')" @close="askOverwrite = null">
      <p>{{ t('files.overwrite_text') }}</p>
      <template #footer>
        <Button variant="ghost" @click="askOverwrite = null">{{ t('common.cancel') }}</Button>
        <Button @click="enqueue(askOverwrite.files, askOverwrite.dir, false)">{{ t('files.overwrite_skip') }}</Button>
        <Button variant="danger" @click="enqueue(askOverwrite.files, askOverwrite.dir, true)">{{ t('files.overwrite_yes') }}</Button>
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.fm { display: grid; gap: var(--sp-3); }
.banner { margin: 0; display: flex; gap: var(--sp-2); align-items: center; padding: var(--sp-3); border-radius: var(--radius); background: var(--surface-2); border: 1px solid var(--warn); }
.panel { display: flex; min-height: 30rem; height: clamp(30rem, calc(100dvh - 14rem), 62rem); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); overflow: hidden; box-shadow: var(--shadow-1); }
.side { flex: none; display: flex; flex-direction: column; min-width: 0; background: var(--surface-2); }
.side-h { display: flex; align-items: center; gap: var(--sp-2); padding: 0 var(--sp-3); height: 2.35rem; border-bottom: 1px solid var(--border); font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-2); font-weight: 600; }
.side-b { flex: 1; overflow: auto; }
.split { flex: none; width: 5px; margin: 0 -2px; z-index: 2; cursor: col-resize; background: transparent; border-left: 1px solid var(--border); touch-action: none; }
.split:hover, .split:focus-visible, .split:active { border-left: 2px solid var(--accent); outline: none; }
.fmain { flex: 1; min-width: 0; display: flex; flex-direction: column; }
.tabs { display: flex; gap: 0; overflow-x: auto; border-bottom: 1px solid var(--border); background: var(--surface-2); flex: none; }
.tab { display: inline-flex; align-items: center; gap: 4px; height: 2.35rem; border-right: 1px solid var(--border); color: var(--text-2); font-size: var(--fs-s); white-space: nowrap; }
.tab.on { background: var(--surface); color: var(--text); box-shadow: inset 0 2px 0 var(--accent); }
button.tab { all: unset; box-sizing: border-box; cursor: pointer; padding: 0 var(--sp-3); display: inline-flex; align-items: center; gap: 6px; height: 2.35rem; border-right: 1px solid var(--border); color: var(--text-2); font-size: var(--fs-s); }
button.tab.on { background: var(--surface); color: var(--text); box-shadow: inset 0 2px 0 var(--accent); }
.tabbtn, .x { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; height: 100%; box-sizing: border-box; }
.tabbtn { padding: 0 4px 0 var(--sp-3); }
.x { padding: 0 var(--sp-2); color: var(--text-3); }
.x:hover { color: var(--text); }
button.tab:focus-visible, .tabbtn:focus-visible, .x:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.dot { width: 0.5rem; height: 0.5rem; border-radius: 50%; background: var(--warn); }
.fmain > :deep(.pane) { flex: 1; overflow: auto; padding: var(--sp-3); }
.area { flex: 1; min-height: 0; display: flex; flex-direction: column; }
.bar { display: flex; align-items: center; gap: var(--sp-1); padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); }
.crumbs { flex: 1; min-width: 0; display: flex; align-items: center; gap: 1px; overflow-x: auto; padding: 0 var(--sp-2); min-height: var(--control-h); border: 1px solid var(--border); border-radius: var(--radius); background: var(--bg); cursor: text; scrollbar-width: none; }
.crumb { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; padding: 0.2rem 0.45rem; border-radius: var(--radius-s); color: var(--text-2); white-space: nowrap; font-size: var(--fs-s); }
.crumb:hover { background: var(--accent-soft); color: var(--accent); }
.crumb:focus-visible { outline: 2px solid var(--focus); }
.crumb[aria-current] { color: var(--text); font-weight: 600; }
.sep { color: var(--text-3); flex: none; }
.pathform { flex: 1; min-width: 0; }
.pathin { width: 100%; font-family: var(--mono); font-size: var(--fs-s); }
.tools { display: flex; align-items: center; gap: var(--sp-1); flex-wrap: wrap; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); }
.tb { all: unset; box-sizing: border-box; cursor: pointer; display: inline-grid; place-items: center; width: 2rem; height: 2rem; border-radius: var(--radius-s); color: var(--text-2); }
.tb:hover:not(:disabled) { background: var(--surface-3); color: var(--text); }
.tb:focus-visible { outline: 2px solid var(--focus); outline-offset: -1px; }
.tb:disabled { opacity: 0.35; cursor: not-allowed; }
.tb[aria-pressed='true'] { background: var(--accent-soft); color: var(--accent); }
.tb.del:hover:not(:disabled) { color: var(--danger); }
.vsep { width: 1px; height: 1.4rem; background: var(--border); margin: 0 var(--sp-1); }
.grow { flex: 1; }
.filter { display: inline-flex; align-items: center; gap: var(--sp-2); color: var(--text-2); }
.filter .control { width: 8.5rem; min-height: 2rem; height: 2rem; }
.seg { display: inline-flex; border: 1px solid var(--border-strong); border-radius: var(--radius); overflow: hidden; }
.seg button { all: unset; cursor: pointer; display: grid; place-items: center; width: 2rem; height: 2rem; color: var(--text-2); }
.seg button[aria-pressed='true'] { background: var(--accent-soft); color: var(--accent); }
.seg button:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.body { position: relative; flex: 1; min-height: 0; overflow: auto; }
.body.drop { box-shadow: inset 0 0 0 2px var(--accent); background: var(--accent-soft); }
.dropmsg { position: absolute; top: var(--sp-3); left: 50%; transform: translateX(-50%); display: inline-flex; gap: var(--sp-2); align-items: center; padding: var(--sp-2) var(--sp-4); border-radius: 999px; background: var(--accent-fill); color: var(--on-accent); font-weight: 600; pointer-events: none; box-shadow: var(--shadow-2); }
.skel { padding: var(--sp-4); }
.errbox { display: grid; justify-items: center; gap: var(--sp-2); padding: var(--sp-6); color: var(--danger); text-align: center; }
.errbox p { margin: 0; color: var(--text); }
.pad { padding: var(--sp-4); margin: 0; }
.status { display: flex; align-items: center; gap: var(--sp-3); padding: 0 var(--sp-3); height: 1.9rem; border-top: 1px solid var(--border); background: var(--surface-2); font-size: var(--fs-xs); color: var(--text-2); flex: none; }
.status .warnc { color: var(--warn); }
.fmt { border: 0; padding: 0; margin: 0; display: grid; gap: var(--sp-2); }
.fmt legend { font-weight: 600; margin-bottom: var(--sp-1); padding: 0; }
.fmt label { display: flex; gap: var(--sp-2); align-items: center; }
.hits { display: grid; gap: 2px; max-height: 22rem; overflow: auto; }
.hit { all: unset; cursor: pointer; display: flex; gap: var(--sp-2); align-items: center; padding: 0.3rem var(--sp-2); width: 100%; box-sizing: border-box; border-radius: var(--radius-s); }
.hit:hover { background: var(--surface-2); }
.hit:focus-visible { outline: 2px solid var(--focus); }
@media (max-width: 860px) {
  .panel { height: calc(100dvh - 11rem); min-height: 24rem; border-radius: var(--radius); }
  .filter .control { width: 7.5rem; }
  .hint { display: none; }
}
</style>
