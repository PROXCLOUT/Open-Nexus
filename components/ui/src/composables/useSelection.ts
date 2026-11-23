import { computed, ref, type Ref } from 'vue'

/** Upper limit per bulk request (`bulk.too_many`). */
export const BULK_MAX = 200

/**
 * Selection for lists with a checkbox column. Rows are picked page by page (kept when paging);
 * "alle passenden Filter" switches to filter mode, where the server resolves the ids (at most 200).
 */
export function useSelection<T>(rowKey: (row: T) => string, rows: Ref<T[]>, total: Ref<number>) {
  const picked = ref(new Set<string>())
  const allMatching = ref(false)

  const pageKeys = computed(() => rows.value.map(rowKey))
  const pageAll = computed(() => pageKeys.value.length > 0 && pageKeys.value.every((k) => allMatching.value || picked.value.has(k)))
  const pageSome = computed(() => !pageAll.value && pageKeys.value.some((k) => picked.value.has(k)))
  const count = computed(() => (allMatching.value ? total.value : picked.value.size))
  const tooMany = computed(() => count.value > BULK_MAX)
  /** The offer "alle N passenden" appears once the whole page is ticked and more rows exist. */
  const canSelectAllMatching = computed(() => pageAll.value && !allMatching.value && total.value > pageKeys.value.length)

  function isSelected(row: T): boolean { return allMatching.value || picked.value.has(rowKey(row)) }
  function toggle(row: T) {
    if (allMatching.value) { allMatching.value = false; picked.value = new Set(pageKeys.value) }
    const next = new Set(picked.value)
    const k = rowKey(row)
    if (next.has(k)) next.delete(k)
    else next.add(k)
    picked.value = next
  }
  function togglePage() {
    if (allMatching.value) { clear(); return }
    const next = new Set(picked.value)
    if (pageAll.value) for (const k of pageKeys.value) next.delete(k)
    else for (const k of pageKeys.value) next.add(k)
    picked.value = next
  }
  function selectAllMatching() { allMatching.value = true }
  function clear() { picked.value = new Set(); allMatching.value = false }

  /** Request fields: explicit `ids`, or the list `filter` when "alle passenden Filter" is active. */
  function target(filter: Record<string, string | number | boolean | undefined> = {}) {
    if (allMatching.value) {
      const clean = Object.fromEntries(Object.entries(filter).filter(([, v]) => v !== undefined && v !== ''))
      return { filter: clean } as { ids?: string[]; filter?: Record<string, unknown> }
    }
    return { ids: [...picked.value] } as { ids?: string[]; filter?: Record<string, unknown> }
  }

  return { picked, allMatching, count, tooMany, pageAll, pageSome, canSelectAllMatching, isSelected, toggle, togglePage, selectAllMatching, clear, target }
}

export type Selection<T> = ReturnType<typeof useSelection<T>>
