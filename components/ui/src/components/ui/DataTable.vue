<script setup lang="ts" generic="T">
import { ArrowDown, ArrowUp, ChevronsUpDown } from 'lucide-vue-next'
import { parseSort } from '@/composables/useTable'

export interface Column { key: string; label: string; sortable?: boolean; align?: 'end'; width?: string; hideSmall?: boolean }
const props = defineProps<{ rows: T[]; columns: Column[]; rowKey: (row: T) => string; sort?: string; loading?: boolean; skeletonRows?: number; caption: string }>()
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
          <th v-for="c in columns" :key="c.key" scope="col" :aria-sort="ariaSort(c)" :class="[{ end: c.align === 'end', small: c.hideSmall }]" :style="{ width: c.width }">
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
            <td v-for="c in columns" :key="c.key" :class="{ small: c.hideSmall }"><span class="bar" aria-hidden="true" /></td>
          </tr>
        </template>
        <template v-else>
          <tr v-for="row in rows" :key="rowKey(row)">
            <td v-for="c in columns" :key="c.key" :class="[{ end: c.align === 'end', small: c.hideSmall }]">
              <slot :name="`cell-${c.key}`" :row="row">{{ (row as Record<string, unknown>)[c.key] ?? '' }}</slot>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
.wrap { overflow: auto; max-height: min(70vh, 56rem); }
table { border-collapse: separate; border-spacing: 0; width: 100%; font-size: var(--fs); }
thead th { position: sticky; top: 0; z-index: 1; background: var(--surface-2); text-align: left; font-size: var(--fs-s); font-weight: 650; color: var(--text-2); padding: 0 var(--sp-4);
  height: 2.5rem; border-bottom: 1px solid var(--border); white-space: nowrap; }
td { padding: 0.65rem var(--sp-4); border-bottom: 1px solid var(--border); vertical-align: middle; height: 3.25rem; }
tbody tr:hover td { background: color-mix(in srgb, var(--accent) 4%, var(--surface)); }
tbody tr:last-child td { border-bottom: 0; }
.end { text-align: right; }
.sort { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 0.3rem; min-height: 2rem; }
.sort:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.idle { opacity: 0.45; }
.bar { display: block; height: 0.9rem; border-radius: var(--radius-s); background: var(--surface-3); animation: pulse 1.4s ease-in-out infinite; }
@keyframes pulse { 50% { opacity: 0.45; } }
@media (max-width: 700px) { .small { display: none; } }
</style>
