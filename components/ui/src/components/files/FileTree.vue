<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronRight, Folder, FolderOpen, HardDrive, Loader2, RotateCw } from 'lucide-vue-next'
import type { TreeRow } from '@/views/files/fileTree'

/** Folder tree (role=tree): flat list of the visible rows with level, roving focus, arrow-key navigation, drop target for moves. */
const props = defineProps<{ rows: TreeRow[]; current: string; dropTarget: string | null }>()
const emit = defineEmits<{
  open: [path: string]
  toggle: [path: string]
  retry: [path: string]
  dragover: [path: string, ev: DragEvent]
  dragleave: [path: string]
  drop: [path: string, ev: DragEvent]
}>()
const { t } = useI18n()
const focused = ref(props.current)
watch(() => props.current, (p) => { focused.value = p })

const label = (r: TreeRow) => (r.depth === 0 ? t('files.root') : r.name)
const focusedIndex = computed(() => Math.max(0, props.rows.findIndex((r) => r.path === focused.value)))
const idOf = (path: string) => `ft-${path}`

function focusRow(i: number) {
  const r = props.rows[Math.min(props.rows.length - 1, Math.max(0, i))]
  if (!r) return
  focused.value = r.path
  document.getElementById(idOf(r.path))?.focus()
}
function onKey(e: KeyboardEvent, r: TreeRow) {
  const i = props.rows.findIndex((x) => x.path === r.path)
  switch (e.key) {
    case 'ArrowDown': e.preventDefault(); focusRow(i + 1); break
    case 'ArrowUp': e.preventDefault(); focusRow(i - 1); break
    case 'Home': e.preventDefault(); focusRow(0); break
    case 'End': e.preventDefault(); focusRow(props.rows.length - 1); break
    case 'ArrowRight':
      e.preventDefault()
      if (!r.expanded) emit('toggle', r.path)
      else focusRow(i + 1)
      break
    case 'ArrowLeft': {
      e.preventDefault()
      if (r.expanded && r.depth > 0) emit('toggle', r.path)
      else { const parent = [...props.rows.slice(0, i)].reverse().find((x) => x.depth === r.depth - 1); if (parent) focusRow(props.rows.indexOf(parent)) }
      break
    }
    case 'Enter': case ' ': e.preventDefault(); emit('open', r.path); break
  }
}
</script>

<template>
  <ul class="tree" role="tree" :aria-label="t('files.tree')">
    <li
      v-for="r in rows" :id="idOf(r.path)" :key="r.path" class="node" role="treeitem" :aria-level="r.depth + 1" :aria-expanded="r.empty === true ? undefined : r.expanded"
      :aria-selected="r.path === current" :tabindex="r.path === rows[focusedIndex]?.path ? 0 : -1" :class="{ cur: r.path === current, drop: r.path === dropTarget }"
      :style="{ '--d': r.depth }" @keydown="onKey($event, r)" @click.stop="emit('open', r.path)" @focus="focused = r.path"
      @dragover="emit('dragover', r.path, $event)" @dragleave="emit('dragleave', r.path)" @drop="emit('drop', r.path, $event)"
    >
      <button v-if="r.empty !== true" type="button" class="chev" tabindex="-1" :aria-label="r.expanded ? t('files.collapse') : t('files.expand')" @click.stop="emit('toggle', r.path)">
        <Loader2 v-if="r.loading" :size="14" class="spin" aria-hidden="true" />
        <ChevronRight v-else :size="14" class="arrow" :class="{ open: r.expanded }" aria-hidden="true" />
      </button>
      <span v-else class="chev" aria-hidden="true" />
      <HardDrive v-if="r.depth === 0" :size="16" aria-hidden="true" class="ico" />
      <component :is="r.expanded ? FolderOpen : Folder" v-else :size="16" aria-hidden="true" class="ico" />
      <span class="lbl">{{ label(r) }}</span>
      <button v-if="r.error" type="button" class="retry" tabindex="-1" :title="r.error" :aria-label="t('files.tree_retry')" @click.stop="emit('retry', r.path)"><RotateCw :size="13" aria-hidden="true" /></button>
    </li>
  </ul>
</template>

<style scoped>
.tree { list-style: none; margin: 0; padding: var(--sp-2) 0; font-size: var(--fs); }
.node { display: flex; align-items: center; gap: 2px; min-height: 1.9rem; padding: 0 var(--sp-2) 0 calc(var(--sp-2) + var(--d) * 0.9rem); cursor: pointer; border-left: 2px solid transparent; color: var(--text-2); user-select: none; }
.node:hover { background: var(--surface-2); color: var(--text); }
.node:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.node.cur { background: var(--accent-soft); color: var(--text); border-left-color: var(--accent); font-weight: 600; }
.node.drop { background: var(--accent-soft); outline: 1px dashed var(--accent); outline-offset: -2px; }
.chev { all: unset; flex: none; width: 1.25rem; height: 1.5rem; display: grid; place-items: center; cursor: pointer; border-radius: var(--radius-s); }
button.chev:hover { background: var(--surface-3); }
.arrow { transition: transform var(--ease); }
.arrow.open { transform: rotate(90deg); }
.ico { flex: none; margin: 0 4px; color: var(--accent); }
.lbl { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.retry { all: unset; cursor: pointer; color: var(--danger); display: grid; place-items: center; width: 1.4rem; height: 1.4rem; }
.spin { animation: spin 0.9s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } .arrow { transition: none; } }
</style>
