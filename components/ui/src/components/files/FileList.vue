<script setup lang="ts">
import { computed, nextTick, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowDown, ArrowUp, ChevronsUpDown, EllipsisVertical, Link2 } from 'lucide-vue-next'
import type { FileEntry, SortDir, SortKey } from '@/views/files/filePath'
import { modeToSymbolic, relativeTime, resolveShortcut, type ShortcutAction } from '@/views/files/fileUi'
import { formatBytes, formatDate } from '@/utils/format'
import FileIcon from './FileIcon.vue'
import InlineName from './InlineName.vue'

export interface Editing { kind: 'rename' | 'file' | 'folder'; name: string; error: string; n: number }

/** Directory content as a table (grid role) or as icon tiles; selection, cursor, keyboard, drag source and drop targets. */
const props = defineProps<{
  entries: FileEntry[]; view: 'list' | 'grid'; selected: ReadonlySet<string>; cursor: string | null; sortKey: SortKey; sortDir: SortDir
  editing: Editing | null; cut: ReadonlySet<string>; dropTarget: string | null; canWrite: boolean; coarse: boolean; allSelected: boolean; someSelected: boolean
}>()
const emit = defineEmits<{
  sort: [key: SortKey]
  pick: [name: string, mods: { ctrl: boolean; shift: boolean }]
  toggle: [name: string]
  toggleAll: []
  open: [e: FileEntry]
  menu: [e: FileEntry | null, x: number, y: number]
  commit: [value: string]
  cancel: []
  shortcut: [action: ShortcutAction]
  move: [delta: number, shift: boolean]
  dragstart: [name: string, ev: DragEvent]
  dragover: [name: string | null, ev: DragEvent]
  dragleave: [name: string | null]
  drop: [name: string | null, ev: DragEvent]
}>()
const { t, locale } = useI18n()
const root = useTemplateRef<HTMLElement>('root')
const rowId = (name: string) => `fl-${encodeURIComponent(name).replace(/%/g, '_')}`
const active = computed(() => (props.cursor ? rowId(props.cursor) : undefined))
watch(() => props.cursor, async (c) => { if (c) { await nextTick(); document.getElementById(rowId(c))?.scrollIntoView({ block: 'nearest' }) } })

const COLS: { key: SortKey; label: string; cls: string }[] = [
  { key: 'name', label: 'files.col_name', cls: '' },
  { key: 'size', label: 'files.col_size', cls: 'end c-size' },
  { key: 'mtime', label: 'files.col_modified', cls: 'c-mtime' },
  { key: 'mode', label: 'files.col_mode', cls: 'c-mode' },
]
const ariaSort = (k: SortKey) => (props.sortKey === k ? (props.sortDir === 'asc' ? 'ascending' : 'descending') : 'none')

function onKeydown(ev: KeyboardEvent) {
  if (props.editing) return
  if (ev.key === 'ArrowDown' || ev.key === 'ArrowRight' && props.view === 'grid') { ev.preventDefault(); emit('move', 1, ev.shiftKey); return }
  if (ev.key === 'ArrowUp' || ev.key === 'ArrowLeft' && props.view === 'grid') { ev.preventDefault(); emit('move', -1, ev.shiftKey); return }
  if (ev.key === 'Home') { ev.preventDefault(); emit('move', -Infinity, ev.shiftKey); return }
  if (ev.key === 'End') { ev.preventDefault(); emit('move', Infinity, ev.shiftKey); return }
  if (ev.key === ' ' && props.cursor) { ev.preventDefault(); emit('toggle', props.cursor); return }
  if (ev.key === 'ContextMenu' || (ev.shiftKey && ev.key === 'F10')) {
    ev.preventDefault()
    const r = props.cursor ? document.getElementById(rowId(props.cursor))?.getBoundingClientRect() : root.value?.getBoundingClientRect()
    const e = props.cursor ? props.entries.find((x) => x.name === props.cursor) ?? null : null
    emit('menu', e, (r?.left ?? 0) + 40, (r?.top ?? 0) + 24)
    return
  }
  const action = resolveShortcut({ key: ev.key, ctrl: ev.ctrlKey, meta: ev.metaKey, shift: ev.shiftKey, alt: ev.altKey })
  if (action) { ev.preventDefault(); emit('shortcut', action) }
}

function onRowClick(e: FileEntry, ev: MouseEvent) {
  if (props.coarse && props.selected.size === 0 && !ev.shiftKey) { emit('open', e); return }
  emit('pick', e.name, { ctrl: ev.ctrlKey || ev.metaKey || (props.coarse && props.selected.size > 0), shift: ev.shiftKey })
}
function onMenu(e: FileEntry | null, ev: MouseEvent) {
  ev.preventDefault()
  ev.stopPropagation()
  emit('menu', e, ev.clientX, ev.clientY)
}
function onMore(e: FileEntry, ev: MouseEvent) {
  ev.stopPropagation()
  const r = (ev.currentTarget as HTMLElement).getBoundingClientRect()
  emit('menu', e, r.left, r.bottom)
}
const isDir = (e: FileEntry) => e.type === 'dir'
const dragProps = (e: FileEntry) => ({
  draggable: props.canWrite && !props.editing,
  onDragstart: (ev: DragEvent) => emit('dragstart', e.name, ev),
  ...(isDir(e) ? {
    onDragover: (ev: DragEvent) => { ev.stopPropagation(); emit('dragover', e.name, ev) },
    onDragleave: () => emit('dragleave', e.name),
    onDrop: (ev: DragEvent) => { ev.stopPropagation(); emit('drop', e.name, ev) },
  } : {}),
})
defineExpose({ focus: () => root.value?.focus() })
const editingNew = computed(() => props.editing && props.editing.kind !== 'rename')
const lt = (e: FileEntry) => (e.mtime ? relativeTime(e.mtime, locale.value) : '–')
</script>

<template>
  <div ref="root" class="list" :class="[view, { coarse }]" tabindex="0" :role="view === 'list' ? 'grid' : 'listbox'" :aria-label="t('files.list_label')" :aria-multiselectable="true" :aria-activedescendant="active" @keydown="onKeydown" @contextmenu="onMenu(null, $event)" @click.self="emit('pick', '', { ctrl: false, shift: false })">
    <table v-if="view === 'list' && (entries.length > 0 || editing)">
      <thead>
        <tr role="row">
          <th scope="col" class="sel"><input type="checkbox" :checked="allSelected" :indeterminate="someSelected" :aria-label="t('files.select_all')" tabindex="-1" @change="emit('toggleAll')" /></th>
          <th v-for="c in COLS" :key="c.key" scope="col" :class="c.cls" :aria-sort="ariaSort(c.key)">
            <button type="button" class="sort" tabindex="-1" @click="emit('sort', c.key)">{{ t(c.label) }}<ArrowUp v-if="sortKey === c.key && sortDir === 'asc'" :size="13" aria-hidden="true" /><ArrowDown v-else-if="sortKey === c.key" :size="13" aria-hidden="true" /><ChevronsUpDown v-else :size="13" aria-hidden="true" class="idle" /></button>
          </th>
          <th scope="col" class="c-owner">{{ t('files.col_owner') }}</th>
          <th scope="col" class="more"><span class="sr-only">{{ t('files.actions') }}</span></th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="editingNew && editing" role="row" class="new">
          <td class="sel" />
          <td colspan="6"><span class="nm"><FileIcon :entry="{ name: editing.name, type: editing.kind === 'folder' ? 'dir' : 'file' }" /><InlineName :key="editing.n" :initial="editing.name" allow-same :label="t(editing.kind === 'folder' ? 'files.name_label_folder' : 'files.name_label_file')" :error="editing.error" @commit="emit('commit', $event)" @cancel="emit('cancel')" /></span></td>
        </tr>
        <tr
          v-for="e in entries" :id="rowId(e.name)" :key="e.name" role="row" :aria-selected="selected.has(e.name)" class="frow"
          :class="{ on: selected.has(e.name), cur: cursor === e.name, cut: cut.has(e.name), drop: dropTarget === e.name }" v-bind="dragProps(e)"
          @click="onRowClick(e, $event)" @dblclick="emit('open', e)" @contextmenu="onMenu(e, $event)"
        >
          <td class="sel" role="gridcell"><input type="checkbox" :checked="selected.has(e.name)" :aria-label="t('files.select_one', { name: e.name })" tabindex="-1" @click.stop="emit('toggle', e.name)" /></td>
          <td role="gridcell">
            <span class="nm">
              <FileIcon :entry="e" />
              <InlineName v-if="editing?.kind === 'rename' && editing.name === e.name" :key="editing.n" :initial="e.name" select-base :label="t('files.name_label_rename')" :error="editing.error" @commit="emit('commit', $event)" @cancel="emit('cancel')" />
              <template v-else><span class="txt">{{ e.name }}</span><span v-if="e.linkTarget" class="lt muted"><Link2 :size="12" aria-hidden="true" /> {{ e.linkTarget }}</span></template>
            </span>
          </td>
          <td role="gridcell" class="end num c-size">{{ e.type === 'dir' ? '–' : formatBytes(e.size) }}</td>
          <td role="gridcell" class="num c-mtime" :title="formatDate(e.mtime)">{{ lt(e) }}</td>
          <td role="gridcell" class="c-mode" :title="`${modeToSymbolic(e.mode, e.type)}  ${e.mode}`"><code class="sym">{{ modeToSymbolic(e.mode, e.type) }}</code> <span class="oct muted">{{ e.mode }}</span></td>
          <td role="gridcell" class="c-owner muted">{{ e.owner }}</td>
          <td role="gridcell" class="more"><button type="button" class="dots" tabindex="-1" :aria-label="t('files.actions_for', { name: e.name })" @click="onMore(e, $event)"><EllipsisVertical :size="16" aria-hidden="true" /></button></td>
        </tr>
      </tbody>
    </table>

    <div v-else-if="view === 'grid' && (entries.length > 0 || editing)" class="tiles">
      <div v-if="editingNew && editing" class="tile new"><FileIcon :entry="{ name: editing.name, type: editing.kind === 'folder' ? 'dir' : 'file' }" :size="40" /><InlineName :key="editing.n" :initial="editing.name" allow-same :label="t(editing.kind === 'folder' ? 'files.name_label_folder' : 'files.name_label_file')" :error="editing.error" @commit="emit('commit', $event)" @cancel="emit('cancel')" /></div>
      <div
        v-for="e in entries" :id="rowId(e.name)" :key="e.name" class="tile" role="option" :aria-selected="selected.has(e.name)"
        :class="{ on: selected.has(e.name), cur: cursor === e.name, cut: cut.has(e.name), drop: dropTarget === e.name }" v-bind="dragProps(e)"
        @click="onRowClick(e, $event)" @dblclick="emit('open', e)" @contextmenu="onMenu(e, $event)"
      >
        <input type="checkbox" class="tick" :checked="selected.has(e.name)" :aria-label="t('files.select_one', { name: e.name })" tabindex="-1" @click.stop="emit('toggle', e.name)" />
        <FileIcon :entry="e" :size="40" />
        <InlineName v-if="editing?.kind === 'rename' && editing.name === e.name" :key="editing.n" :initial="e.name" select-base :label="t('files.name_label_rename')" :error="editing.error" @commit="emit('commit', $event)" @cancel="emit('cancel')" />
        <span v-else class="txt" :title="e.name">{{ e.name }}</span>
        <span class="sub muted">{{ e.type === 'dir' ? t('files.kind_folder') : formatBytes(e.size) }}</span>
      </div>
    </div>
    <slot />
  </div>
</template>

<style scoped>
.list { position: relative; container-type: inline-size; min-height: 12rem; outline: none; }
.list:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
table { width: 100%; border-collapse: collapse; }
th, td { text-align: left; padding: 0 var(--sp-3); height: 2.35rem; border-bottom: 1px solid var(--border); white-space: nowrap; }
.coarse th, .coarse td { height: 3rem; }
thead th { position: sticky; top: 0; z-index: 1; background: var(--surface); font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-2); }
.sort { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; font-weight: 600; }
.idle { opacity: 0.4; }
.sort:hover { color: var(--text); }
.end { text-align: right; }
.num { font-variant-numeric: tabular-nums; }
.sel { width: 2.5rem; padding-right: 0; }
.more { width: 2.5rem; padding: 0 4px; text-align: center; }
input[type='checkbox'] { width: 1rem; height: 1rem; accent-color: var(--accent); cursor: pointer; }
.frow { cursor: default; user-select: none; }
.frow:hover { background: var(--surface-2); }
.frow.on { background: var(--accent-soft); }
.frow.cur { box-shadow: inset 2px 0 0 var(--accent); }
.list:focus-visible .frow.cur { outline: 1px solid var(--focus); outline-offset: -1px; }
.frow.cut { opacity: 0.55; }
.frow.drop, .tile.drop { background: var(--accent-soft); outline: 2px dashed var(--accent); outline-offset: -2px; }
.nm { display: inline-flex; align-items: center; gap: var(--sp-2); min-width: 0; max-width: 100%; }
.txt { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lt { display: inline-flex; align-items: center; gap: 3px; font-size: var(--fs-xs); margin-left: var(--sp-2); }
td:nth-child(2) { max-width: 0; width: 100%; }
.sym { font: var(--fs-xs) var(--mono); color: var(--text-2); }
.oct { font: var(--fs-xs) var(--mono); }
.dots { all: unset; cursor: pointer; display: inline-grid; place-items: center; width: 1.9rem; height: 1.9rem; border-radius: var(--radius-s); color: var(--text-2); opacity: 0; }
.frow:hover .dots, .frow.cur .dots, .coarse .dots, .dots:focus-visible { opacity: 1; }
.dots:hover { background: var(--surface-3); }
.dots:focus-visible { outline: 2px solid var(--focus); }
.new td { background: var(--accent-soft); }
.tiles { display: grid; grid-template-columns: repeat(auto-fill, minmax(7.5rem, 1fr)); gap: var(--sp-2); padding: var(--sp-3); }
.tile { position: relative; display: grid; justify-items: center; align-content: start; gap: 4px; padding: var(--sp-3) var(--sp-2); border: 1px solid transparent; border-radius: var(--radius); text-align: center; user-select: none; min-height: 6.5rem; }
.tile:hover { background: var(--surface-2); }
.tile.on { background: var(--accent-soft); border-color: var(--accent); }
.tile.cur { outline: 1px solid var(--focus); }
.tile.cut { opacity: 0.55; }
.tile .txt { max-width: 100%; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; white-space: normal; overflow-wrap: anywhere; font-size: var(--fs-s); }
.sub { font-size: var(--fs-xs); }
.tick { position: absolute; left: 6px; top: 6px; opacity: 0; }
.tile:hover .tick, .tile.on .tick, .coarse .tick { opacity: 1; }
@container (max-width: 860px) { .c-owner { display: none; } }
@container (max-width: 700px) { .c-mode { display: none; } }
@container (max-width: 520px) { .c-mtime { display: none; } }
@container (max-width: 380px) { .c-size { display: none; } }
</style>
