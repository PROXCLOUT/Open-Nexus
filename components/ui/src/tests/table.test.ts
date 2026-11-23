import { effectScope, nextTick, ref } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { clampPage, nextSort, pageCount, parseSort, useTable, type TableParams } from '../composables/useTable'
import { pageOf } from '../api/lists'
import type { Page } from '../api/types'

const rows = Array.from({ length: 55 }, (_, i) => ({ id: i + 1, name: `item-${String(55 - i).padStart(2, '0')}` }))

function fakeServer(delay = 0) {
  const calls: TableParams[] = []
  const fetchPage = async (p: TableParams): Promise<Page<(typeof rows)[number]>> => {
    calls.push({ ...p })
    if (delay) await new Promise((r) => setTimeout(r, delay))
    return pageOf(rows, p, ['name'])
  }
  return { calls, fetchPage }
}
const settle = async () => { for (let i = 0; i < 5; i++) await Promise.resolve(); await nextTick() }

afterEach(() => { vi.useRealTimers() })

describe('sort helpers', () => {
  it('starts ascending and toggles the same field', () => {
    expect(nextSort(undefined, 'name')).toBe('name')
    expect(nextSort('name', 'name')).toBe('-name')
    expect(nextSort('-name', 'name')).toBe('name')
    expect(nextSort('name', 'createdAt')).toBe('createdAt')
  })
  it('parses direction', () => {
    expect(parseSort('-name')).toEqual({ field: 'name', dir: 'desc' })
    expect(parseSort('name')).toEqual({ field: 'name', dir: 'asc' })
    expect(parseSort(undefined)).toBeNull()
  })
})

describe('pagination helpers', () => {
  it('computes page counts (at least one page)', () => {
    expect(pageCount(0, 25)).toBe(1)
    expect(pageCount(25, 25)).toBe(1)
    expect(pageCount(26, 25)).toBe(2)
    expect(pageCount(55, 10)).toBe(6)
  })
  it('clamps pages into range', () => {
    expect(clampPage(0, 55, 10)).toBe(1)
    expect(clampPage(99, 55, 10)).toBe(6)
    expect(clampPage(3, 55, 10)).toBe(3)
    expect(clampPage(Number.NaN, 55, 10)).toBe(1)
  })
})

describe('useTable', () => {
  it('loads the first page with the {items,total,page,perPage} envelope', async () => {
    const s = fakeServer()
    const scope = effectScope()
    const t = scope.run(() => useTable(s.fetchPage, { perPage: 10, sort: 'name' }))!
    await settle()
    expect(t.items.value).toHaveLength(10)
    expect(t.total.value).toBe(55)
    expect(t.pages.value).toBe(6)
    expect(s.calls[0]).toMatchObject({ page: 1, perPage: 10, sort: 'name' })
    scope.stop()
  })

  it('changes page and keeps the sort', async () => {
    const s = fakeServer()
    const scope = effectScope()
    const t = scope.run(() => useTable(s.fetchPage, { perPage: 10, sort: 'name' }))!
    await settle()
    t.setPage(3)
    await settle()
    expect(s.calls.at(-1)).toMatchObject({ page: 3, sort: 'name' })
    expect(t.items.value[0].name).toBe('item-21')
    t.setPage(99) // clamped to the last page
    await settle()
    expect(t.page.value).toBe(6)
    expect(t.items.value).toHaveLength(5)
    scope.stop()
  })

  it('sorting toggles direction and returns to page 1', async () => {
    const s = fakeServer()
    const scope = effectScope()
    const t = scope.run(() => useTable(s.fetchPage, { perPage: 10 }))!
    await settle()
    t.setPage(2)
    await settle()
    t.toggleSort('name')
    await settle()
    expect(t.sort.value).toBe('name')
    expect(t.page.value).toBe(1)
    expect(t.items.value[0].name).toBe('item-01')
    t.toggleSort('name')
    await settle()
    expect(t.sort.value).toBe('-name')
    expect(t.items.value[0].name).toBe('item-55')
    scope.stop()
  })

  it('debounces the search and resets to page 1', async () => {
    vi.useFakeTimers()
    const s = fakeServer()
    const scope = effectScope()
    const t = scope.run(() => useTable(s.fetchPage, { perPage: 10, sort: 'name', searchDelayMs: 100 }))!
    await vi.advanceTimersByTimeAsync(0)
    const before = s.calls.length
    t.q.value = 'item-0'
    t.q.value = 'item-07'
    await vi.advanceTimersByTimeAsync(50)
    expect(s.calls.length).toBe(before) // still waiting
    await vi.advanceTimersByTimeAsync(100)
    expect(s.calls.length).toBe(before + 1)
    expect(s.calls.at(-1)).toMatchObject({ q: 'item-07', page: 1 })
    expect(t.total.value).toBe(1)
    scope.stop()
  })

  it('reloads when a filter changes and sends it to the server', async () => {
    const s = fakeServer()
    const filters = ref<Record<string, string>>({ status: '' })
    const scope = effectScope()
    const t = scope.run(() => useTable(s.fetchPage, { filters }))!
    await settle()
    expect('status' in s.calls[0]).toBe(false) // empty filters are not sent
    filters.value = { status: 'active' }
    await settle()
    expect(s.calls.at(-1)).toMatchObject({ status: 'active', page: 1 })
    expect(t.error.value).toBe('')
    scope.stop()
  })

  it('ignores a stale answer when a newer request is in flight', async () => {
    vi.useFakeTimers()
    let n = 0
    const fetchPage = async (p: TableParams): Promise<Page<{ id: number }>> => {
      const mine = ++n
      await new Promise((r) => setTimeout(r, mine === 1 ? 200 : 10)) // first request answers last
      return { items: [{ id: mine }], total: 1, page: p.page, perPage: p.perPage }
    }
    const scope = effectScope()
    const t = scope.run(() => useTable(fetchPage, { perPage: 10 }))!
    t.toggleSort('id')
    await vi.advanceTimersByTimeAsync(300)
    expect(t.items.value).toEqual([{ id: 2 }])
    scope.stop()
  })
})

describe('pageOf (client side paging for fan-out lists)', () => {
  it('filters, sorts and slices', () => {
    const page = pageOf(rows, { page: 2, perPage: 10, q: 'item-', sort: '-name' }, ['name'])
    expect(page.total).toBe(55)
    expect(page.items).toHaveLength(10)
    expect(page.items[0].name).toBe('item-45')
  })
})
