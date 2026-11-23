import { computed, onScopeDispose, ref, watch, type Ref } from 'vue'
import type { Page } from '@/api/types'
import { errorMessage } from './useApi'

export interface TableParams {
  page: number
  perPage: number
  q?: string
  sort?: string
  [filter: string]: string | number | boolean | undefined
}

/** Click on a sortable header: new field starts ascending, the same field toggles (`field` <-> `-field`). */
export function nextSort(current: string | undefined, field: string): string {
  return current === field ? `-${field}` : field
}

/** Splits `-field` into direction and field. */
export function parseSort(sort: string | undefined): { field: string; dir: 'asc' | 'desc' } | null {
  if (!sort) return null
  return sort.startsWith('-') ? { field: sort.slice(1), dir: 'desc' } : { field: sort, dir: 'asc' }
}

export function pageCount(total: number, perPage: number): number {
  return Math.max(1, Math.ceil(total / Math.max(1, perPage)))
}

/** 1-based page clamped into the valid range. */
export function clampPage(page: number, total: number, perPage: number): number {
  return Math.min(Math.max(1, Math.floor(page) || 1), pageCount(total, perPage))
}

export interface TableOptions {
  perPage?: number
  sort?: string
  /** Extra filters (status, kind, ...); a change resets to page 1 and reloads. */
  filters?: Ref<Record<string, string>>
  searchDelayMs?: number
}

export type Table<T> = ReturnType<typeof useTable<T>>

/** Server-side paginated, sortable, searchable list over `{items,total,page,perPage}` endpoints. */
export function useTable<T>(fetchPage: (params: TableParams) => Promise<Page<T>>, options: TableOptions = {}) {
  const items = ref<T[]>([]) as Ref<T[]>
  const total = ref(0)
  const page = ref(1)
  const perPage = ref(options.perPage ?? 25)
  const sort = ref<string | undefined>(options.sort)
  const q = ref('')
  const loading = ref(true)
  const error = ref('')
  const filters: Ref<Record<string, string>> = options.filters ?? ref({})
  let seq = 0
  let timer: ReturnType<typeof setTimeout> | undefined

  const pages = computed(() => pageCount(total.value, perPage.value))

  async function reload() {
    const mine = ++seq
    loading.value = true
    try {
      const params: TableParams = { page: page.value, perPage: perPage.value }
      if (q.value.trim()) params.q = q.value.trim()
      if (sort.value) params.sort = sort.value
      for (const [k, v] of Object.entries(filters.value)) if (v !== undefined && v !== '') params[k] = v
      const res = await fetchPage(params)
      if (mine !== seq) return // a newer request is in flight; drop this answer
      items.value = res.items
      total.value = res.total
      error.value = ''
    } catch (e) {
      if (mine !== seq) return
      error.value = errorMessage(e)
    } finally {
      if (mine === seq) loading.value = false
    }
  }

  function setPage(n: number) {
    page.value = clampPage(n, total.value, perPage.value)
  }
  function toggleSort(field: string) { sort.value = nextSort(sort.value, field) }

  watch([page, perPage, sort], () => { void reload() })
  watch(filters, () => { page.value === 1 ? void reload() : (page.value = 1) }, { deep: true })
  watch(sort, () => { page.value = 1 })
  watch(q, () => {
    clearTimeout(timer)
    timer = setTimeout(() => { page.value === 1 ? void reload() : (page.value = 1) }, options.searchDelayMs ?? 250)
  })
  onScopeDispose(() => clearTimeout(timer))
  void reload()

  return { items, total, page, perPage, sort, q, loading, error, pages, reload, setPage, toggleSort }
}
