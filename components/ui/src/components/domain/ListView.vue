<script setup lang="ts" generic="T">
import { computed, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { Search, RefreshCw, SearchX, Rows3, Rows4 } from 'lucide-vue-next'
import { usePrefs } from '@/composables/usePrefs'
import type { Table } from '@/composables/useTable'
import DataTable, { type Column, type RowSelection } from '@/components/ui/DataTable.vue'
import Pagination from '@/components/ui/Pagination.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Button from '@/components/ui/Button.vue'

/** Standard list: search + filters, sortable table, empty state, pagination. Cells come from `cell-<column>` slots. */
const props = defineProps<{
  table: Table<T>; columns: Column[]; rowKey: (row: T) => string; caption: string
  emptyTitle: string; emptyText?: string; emptyIcon?: Component; searchable?: boolean; filtered?: boolean; selection?: RowSelection<T>; rowTo?: (row: T) => string | undefined; rowClick?: (row: T) => void
}>()
const { t } = useI18n()
const { density } = usePrefs()

const noResults = computed(() => !props.table.loading.value && !props.table.error.value && props.table.items.value.length === 0)
const searching = computed(() => !!props.table.q.value.trim() || !!props.filtered)
</script>

<template>
  <div class="list stack">
    <div class="toolbar">
      <label v-if="searchable !== false" class="search">
        <Search :size="16" aria-hidden="true" />
        <span class="sr-only">{{ t('table.search') }}</span>
        <input v-model="table.q.value" type="search" :placeholder="t('table.search')" autocomplete="off" />
      </label>
      <div class="filters"><slot name="filters" /></div>
      <div class="end">
        <slot name="actions" />
        <button type="button" class="dens" :aria-pressed="density === 'compact'" :aria-label="t('table.compact')" :title="t('table.compact')" @click="density = density === 'compact' ? 'comfortable' : 'compact'">
          <component :is="density === 'compact' ? Rows4 : Rows3" :size="16" aria-hidden="true" />
        </button>
      </div>
    </div>
    <div class="panel">
      <div v-if="table.error.value" class="errbox" role="alert">
        <span>{{ table.error.value }}</span>
        <Button size="s" :icon="RefreshCw" @click="table.reload()">{{ t('common.retry') }}</Button>
      </div>
      <template v-if="!noResults || table.error.value">
        <DataTable
          :rows="table.items.value" :columns="columns" :row-key="rowKey" :sort="table.sort.value" :loading="table.loading.value" :caption="caption" :selection="selection" :row-to="rowTo" :row-click="rowClick"
          @sort="table.toggleSort"
        >
          <template v-for="c in columns" #[`cell-${c.key}`]="{ row }" :key="c.key">
            <slot :name="`cell-${c.key}`" :row="row as T">{{ (row as Record<string, unknown>)[c.key] ?? '' }}</slot>
          </template>
        </DataTable>
        <Pagination :page="table.page.value" :per-page="table.perPage.value" :total="table.total.value" @update:page="table.setPage" />
      </template>
      <EmptyState v-else-if="searching" :icon="SearchX" :title="t('table.no_results')" :text="t('table.no_results_hint')" />
      <EmptyState v-else :icon="emptyIcon" :title="emptyTitle" :text="emptyText"><slot name="empty-action" /></EmptyState>
    </div>
  </div>
</template>

<style scoped>
.toolbar { display: flex; gap: var(--sp-3); flex-wrap: wrap; align-items: flex-end; }
.search { position: relative; flex: 1 1 14rem; max-width: 24rem; display: block; }
.search svg { position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); color: var(--text-3); pointer-events: none; }
.search input { width: 100%; min-height: var(--control-h); padding: 0.4rem 0.7rem 0.4rem 2.25rem; border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text); font: inherit; transition: border-color var(--ease), box-shadow var(--ease); }
.search input:focus-visible { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 28%, transparent); }
.filters { display: flex; gap: var(--sp-2); flex-wrap: wrap; align-items: center; }
.end { margin-left: auto; display: flex; gap: var(--sp-2); flex-wrap: wrap; align-items: center; }
.dens { display: grid; place-items: center; width: var(--control-h); height: var(--control-h); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text-2); cursor: pointer; transition: background var(--ease); }
.dens:hover { background: var(--surface-2); color: var(--text); }
.dens[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); border-color: transparent; }
.panel { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-1); overflow: hidden; }
.errbox { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); padding: var(--sp-3) var(--sp-4); color: var(--danger); border-bottom: 1px solid var(--border); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
</style>
