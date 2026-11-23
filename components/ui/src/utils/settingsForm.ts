/** Helpers for the generic settings form: dot paths into a section object, change detection, contrast check. */

type Obj = Record<string, unknown>
const isObj = (v: unknown): v is Obj => typeof v === 'object' && v !== null && !Array.isArray(v)

export function getPath(root: unknown, path: string): unknown {
  let cur: unknown = root
  for (const part of path.split('.')) {
    if (!isObj(cur)) return undefined
    cur = cur[part]
  }
  return cur
}

/** Returns a copy of `root` with `path` set (intermediate objects are created). */
export function setPath(root: Obj, path: string, value: unknown): Obj {
  const parts = path.split('.')
  const out: Obj = { ...root }
  let cur = out
  for (let i = 0; i < parts.length - 1; i++) {
    const next = cur[parts[i]]
    cur[parts[i]] = isObj(next) ? { ...next } : {}
    cur = cur[parts[i]] as Obj
  }
  cur[parts[parts.length - 1]] = value
  return out
}

const same = (a: unknown, b: unknown) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null)

/**
 * Merge patch for the changed leaf fields only (`changes` of PATCH /system/settings/{section}).
 * Secrets that stayed empty are left out, so an untouched password is never sent.
 */
export function buildChanges(fields: { path: string; secret?: boolean }[], original: unknown, current: unknown): Obj {
  let changes: Obj = {}
  for (const f of fields) {
    const next = getPath(current, f.path)
    if (f.secret && (next === undefined || next === null)) continue
    if (!same(getPath(original, f.path), next)) changes = setPath(changes, f.path, next === undefined ? null : next)
  }
  return changes
}

export function hasChanges(changes: Obj): boolean { return Object.keys(changes).length > 0 }

/** Lines <-> list for list fields (one entry per line, blanks dropped). */
export const linesToList = (s: string): string[] => s.split('\n').map((x) => x.trim()).filter(Boolean)
export const listToLines = (v: unknown): string => (Array.isArray(v) ? v.join('\n') : '')

/** WCAG contrast ratio of two #rrggbb colours; null for invalid input. */
export function contrastRatio(a: string, b: string): number | null {
  const lum = (hex: string): number | null => {
    const m = /^#([0-9a-f]{6})$/i.exec(hex)
    if (!m) return null
    const n = parseInt(m[1], 16)
    const ch = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((c) => { const s = c / 255; return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4 })
    return 0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2]
  }
  const la = lum(a)
  const lb = lum(b)
  if (la === null || lb === null) return null
  const [hi, lo] = la > lb ? [la, lb] : [lb, la]
  return (hi + 0.05) / (lo + 0.05)
}
