/** Lazy folder tree state: pure flattening plus the small loader state used by the tree component. */
import { reactive, ref } from 'vue'
import { errorMessage } from '@/composables/useApi'
import { filesApi, type FileScope } from './filesApi'
import { joinPath, normalizePath, sortEntries } from './filePath'

export interface TreeNode { path: string; name: string; dirs: string[] | null; loading: boolean; error: string }
/** `empty`: null = children not loaded yet. */
export interface TreeRow { path: string; name: string; depth: number; expanded: boolean; loading: boolean; error: string; empty: boolean | null }

/** The visible rows of the tree (depth-first, only below expanded nodes). */
export function flattenTree(nodes: Readonly<Record<string, TreeNode>>, expanded: ReadonlySet<string>, rootPath = '/'): TreeRow[] {
  const rows: TreeRow[] = []
  const walk = (path: string, depth: number) => {
    const n = nodes[path]
    const isOpen = expanded.has(path)
    rows.push({ path, name: n?.name ?? (path === '/' ? '' : path.split('/').pop() ?? ''), depth, expanded: isOpen, loading: n?.loading ?? false, error: n?.error ?? '', empty: n?.dirs ? n.dirs.length === 0 : null })
    if (isOpen && n?.dirs) for (const d of n.dirs) walk(joinPath(path, d), depth + 1)
  }
  walk(rootPath, 0)
  return rows
}

/** All ancestors of a path including the root: "/a/b" -> ["/", "/a"] (the folder itself is not included). */
export function ancestors(path: string): string[] {
  const parts = normalizePath(path).split('/').filter(Boolean)
  const out = ['/']
  for (let i = 1; i < parts.length; i++) out.push('/' + parts.slice(0, i).join('/'))
  return out
}

export function useFileTree(getScope: () => FileScope) {
  const nodes = reactive<Record<string, TreeNode>>({})
  const expanded = ref<Set<string>>(new Set(['/']))
  const ensure = (path: string): TreeNode => (nodes[path] ??= { path, name: path === '/' ? '' : path.split('/').pop() ?? '', dirs: null, loading: false, error: '' })

  async function load(path: string, force = false) {
    const n = ensure(path)
    if (n.loading || (n.dirs && !force)) return
    n.loading = true
    n.error = ''
    try {
      const l = await filesApi.list(getScope(), path)
      n.dirs = sortEntries(l.entries.filter((e) => e.type === 'dir'), 'name', 'asc').map((e) => e.name)
    } catch (e) { n.error = errorMessage(e) } finally { n.loading = false }
  }

  async function expand(path: string) {
    expanded.value = new Set(expanded.value).add(path)
    await load(path)
  }
  function collapse(path: string) {
    const next = new Set(expanded.value)
    next.delete(path)
    expanded.value = next
  }
  const toggle = (path: string) => (expanded.value.has(path) ? Promise.resolve(collapse(path)) : expand(path))

  /** Opens all ancestors of `path` (loaded in parallel); the folder itself is expanded too and filled by `seed` from the list view. */
  async function reveal(path: string) {
    const here = normalizePath(path)
    expanded.value = new Set([...expanded.value, ...ancestors(here), here])
    await Promise.all(ancestors(here).map((a) => load(a)))
  }

  /** The list view already has this folder's entries: no second request for the tree. */
  function seed(path: string, entries: readonly { name: string; type: string }[]) {
    const n = ensure(normalizePath(path))
    n.error = ''
    n.dirs = entries.filter((e) => e.type === 'dir').map((e) => e.name).sort((a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' }))
  }

  /** Reload the given folders if they were loaded before (after operations). */
  async function refresh(paths: string[]) {
    await Promise.all([...new Set(paths.map(normalizePath))].filter((p) => nodes[p]?.dirs).map((p) => load(p, true)))
  }
  function reset() {
    for (const k of Object.keys(nodes)) delete nodes[k]
    expanded.value = new Set(['/'])
  }
  return { nodes, expanded, load, expand, collapse, toggle, reveal, seed, refresh, reset }
}
