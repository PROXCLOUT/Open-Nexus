// Node 20 lacks Map.groupBy / Object.groupBy, which vitest's reporter uses when a test fails.
// Without this polyfill a failing test would crash the reporter instead of printing the failure.
type Grouper = <T, K>(items: Iterable<T>, key: (item: T, index: number) => K) => Map<K, T[]>

const g = Map as unknown as { groupBy?: Grouper }
if (typeof g.groupBy !== 'function') {
  g.groupBy = (items, key) => {
    const out = new Map<unknown, unknown[]>()
    let i = 0
    for (const item of items) {
      const k = key(item, i++)
      const list = out.get(k)
      if (list) list.push(item)
      else out.set(k, [item])
    }
    return out as never
  }
}

const o = Object as unknown as { groupBy?: (items: Iterable<unknown>, key: (item: unknown, index: number) => string) => Record<string, unknown[]> }
if (typeof o.groupBy !== 'function') {
  o.groupBy = (items, key) => {
    const out: Record<string, unknown[]> = {}
    let i = 0
    for (const item of items) (out[key(item, i++)] ??= []).push(item)
    return out
  }
}
