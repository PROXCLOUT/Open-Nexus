<script setup lang="ts" generic="T">
import { ArrowDown, ArrowUp, ChevronsUpDown } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { parseSort } from '@/composables/useTable'

export interface Column { key: string; label: string; sortable?: boolean; align?: 'end'; width?: string; hideSmall?: boolean }
/** Optional checkbox column (bulk actions); see `useSelection`. */
export interface RowSelection<R> { isSelected: (row: R) => boolean; toggle: (row: R) => void; togglePage: () => void; pageAll: { value: boolean }; pageSome: { value: boolean } }
const props = defineProps<{ rows: T[]; columns: Column[]; rowKey: (row: T) => string; sort?: string; loading?: boolean; skeletonRows?: number; caption: string; selection?: RowSelection<T> }>()
const { t } = useI18n()
const emit = defineEmits<{ sort: [field: string] }>()

const active = () => parseSort(props.sort)
function ariaSort(c: Column) {
  const s = active()
  return !c.sortable ? undefined : s?.field === c.key ? (s.dir === 'asc' ? 'ascending' : 'descending') : 'none'
}
</script>

<template>
  <div class="wrap">
    <table>
      <caption class="sr-only">{{ caption }}</caption>
      <thead>
        <tr>
          <th v-if="selection" scope="col" class="sel">
            <input type="checkbox" :checked="selection.pageAll.value" :indeterminate="selection.pageSome.value" :aria-label="t('bulk.select_page')" @change="selection.togglePage()" />
          </th>
          <th v-for="c in columns" :key="c.key" scope="col" :aria-sort="ariaSort(c)" :class="{ end: c.align === 'end', hide: c.hideSmall }" :style="{ width: c.width }">
            <button v-if="c.sortable" type="button" class="sort" @click="emit('sort', c.key)">
              {{ c.label }}
              <ArrowUp v-if="active()?.field === c.key && active()?.dir === 'asc'" :size="13" aria-hidden="true" />
              <ArrowDown v-else-if="active()?.field === c.key" :size="13" aria-hidden="true" />
              <ChevronsUpDown v-else :size="13" class="idle" aria-hidden="true" />
            </button>
            <template v-else>{{ c.label }}</template>
          </th>
        </tr>
      </thead>
      <tbody>
        <template v-if="loading && !rows.length">
          <tr v-for="n in skeletonRows ?? 6" :key="`s${n}`" class="skel">
            <td v-if="selection" class="sel" />
            <td v-for="c in columns" :key="c.key" :class="{ hide: c.hideSmall }"><span class="bar" aria-hidden="true" /></td>
          </tr>
        </template>
        <template v-else>
          <tr v-for="row in rows" :key="rowKey(row)" :class="{ picked: selection?.isSelected(row) }">
            <td v-if="selection" class="sel"><input type="checkbox" :checked="selection.isSelected(row)" :aria-label="t('bulk.select_row')" @change="selection.toggle(row)" /></td>
            <td v-for="c in columns" :key="c.key" :class="{ end: c.align === 'end', hide: c.hideSmall }">
              <slot :name="`cell-${c.key}`" :row="row">{{ (row as Record<string, unknown>)[c.key] ?? '' }}</slot>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.wrap { overflow: auto; max-height: min(72vh, 56rem); }
table { border-collapse: separate; border-spacing: 0; width: 100%; font-size: var(--fs); }
thead th { position: sticky; top: 0; z-index: 1; background: var(--surface-2); text-align: left; font-size: var(--fs-xs); font-weight: 650; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-2); padding: 0 var(--sp-4);
  height: 2.5rem; border-bottom: 1px solid var(--border); white-space: nowrap; }
td { padding: 0.5rem var(--sp-4); border-bottom: 1px solid var(--border); vertical-align: middle; height: var(--row-h); transition: background var(--ease); }
tbody tr:hover td { background: var(--surface-2); }
tbody tr:last-child td { border-bottom: 0; }
.end { text-align: right; }
.sel { width: 2.75rem; padding-inline: var(--sp-3); }
.sel input { width: 1.1rem; height: 1.1rem; accent-color: var(--accent-fill); cursor: pointer; }
tr.picked td { background: var(--accent-soft); }
.sort { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 0.3rem; min-height: 2rem; border-radius: var(--radius-s); }
.sort:hover { color: var(--text); }
.sort:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
th[aria-sort="ascending"], th[aria-sort="descending"] { color: var(--text); }
.idle { opacity: 0.45; }
.bar { display: block; height: 0.9rem; border-radius: var(--radius-s); background: linear-gradient(90deg, var(--surface-2), var(--surface-3), var(--surface-2)); background-size: 200% 100%; animation: shimmer 1.4s ease-in-out infinite; }
@keyframes shimmer { from { background-position: 200% 0; } to { background-position: -200% 0; } }
@media (max-width: 700px) { .hide { display: none; } }
</style>
