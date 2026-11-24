/**
 * Pure helpers of the file manager: paths, breadcrumbs, sorting, filtering, selection, permissions, file kinds.
 * No Vue and no API in here, so everything is unit-testable.
 */
import type { S } from '@/api/types'

export type FileEntry = S['FileEntry']

/** Absolute path inside the environment root: collapses `//` and `.`, resolves `..` but never above the root. */
export function normalizePath(p: string | null | undefined): string {
  const out: string[] = []
  for (const part of (p ?? '').split('/')) {
    if (part === '' || part === '.') continue
    if (part === '..') out.pop()
    else out.push(part)
  }
  return '/' + out.join('/')
}

export function joinPath(dir: string, name: string): string {
  return normalizePath(`${dir}/${name}`)
}

export function parentPath(p: string): string {
  const parts = normalizePath(p).split('/').filter(Boolean)
  parts.pop()
  return '/' + parts.join('/')
}

export function baseName(p: string): string {
  return normalizePath(p).split('/').filter(Boolean).pop() ?? ''
}

export interface Crumb { name: string; path: string; root: boolean }

/** "/a/b" -> [root, a, b]; every crumb knows the full path it leads to. */
export function breadcrumbs(path: string): Crumb[] {
  const parts = normalizePath(path).split('/').filter(Boolean)
  const crumbs: Crumb[] = [{ name: '', path: '/', root: true }]
  parts.forEach((name, i) => crumbs.push({ name, path: '/' + parts.slice(0, i + 1).join('/'), root: false }))
  return crumbs
}

/** A single file or folder name: no `/`, no control characters, not `.`/`..`, at most 255 characters. */
export function isValidName(name: string): boolean {
  const n = name.trim()
  // eslint-disable-next-line no-control-regex
  return n.length > 0 && n.length <= 255 && n !== '.' && n !== '..' && !/[/\\\u0000-\u001f]/.test(n)
}

// ── Sorting and filtering ────────────────────────────────────────────────────────────────────────

export type SortKey = 'name' | 'size' | 'mtime' | 'mode'
export type SortDir = 'asc' | 'desc'

/** Folders always first; then by the chosen column (names compared naturally and case-insensitively). */
export function sortEntries(entries: readonly FileEntry[], key: SortKey, dir: SortDir): FileEntry[] {
  const sign = dir === 'asc' ? 1 : -1
  const cmpName = (a: FileEntry, b: FileEntry) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' })
  return [...entries].sort((a, b) => {
    const ad = a.type === 'dir' ? 0 : 1
    const bd = b.type === 'dir' ? 0 : 1
    if (ad !== bd) return ad - bd
    let c = 0
    if (key === 'size') c = a.size - b.size
    else if (key === 'mtime') c = Date.parse(a.mtime) - Date.parse(b.mtime)
    else if (key === 'mode') c = a.mode.localeCompare(b.mode)
    else c = cmpName(a, b)
    return c !== 0 ? sign * c : cmpName(a, b)
  })
}

export function filterEntries(entries: readonly FileEntry[], q: string): FileEntry[] {
  const needle = q.trim().toLowerCase()
  return needle ? entries.filter((e) => e.name.toLowerCase().includes(needle)) : [...entries]
}

// ── Selection (by name inside the current folder) ────────────────────────────────────────────────

/** Ctrl/Cmd-click: toggles one name. */
export function toggleSelection(selected: ReadonlySet<string>, name: string): Set<string> {
  const next = new Set(selected)
  if (next.has(name)) next.delete(name)
  else next.add(name)
  return next
}

/** Shift-click: everything between the anchor and the target in the visible order (anchor missing: only the target). */
export function rangeSelection(order: readonly string[], anchor: string | null, target: string): Set<string> {
  const a = anchor ? order.indexOf(anchor) : -1
  const b = order.indexOf(target)
  if (b < 0) return new Set()
  if (a < 0) return new Set([target])
  const [from, to] = a < b ? [a, b] : [b, a]
  return new Set(order.slice(from, to + 1))
}

/** Header checkbox: all visible entries, or none when they are all selected already. */
export function toggleAll(order: readonly string[], selected: ReadonlySet<string>): Set<string> {
  return order.length > 0 && order.every((n) => selected.has(n)) ? new Set() : new Set(order)
}

/** Drop names that no longer exist after a reload or filter change. */
export function pruneSelection(selected: ReadonlySet<string>, existing: readonly string[]): Set<string> {
  const have = new Set(existing)
  return new Set([...selected].filter((n) => have.has(n)))
}

// ── Permissions ──────────────────────────────────────────────────────────────────────────────────

export interface Bits { r: boolean; w: boolean; x: boolean }
export interface ModeBits { owner: Bits; group: Bits; other: Bits }

/** "0644" or "644" -> checkbox state; anything unreadable gives all false. */
export function modeToBits(mode: string): ModeBits {
  const digits = /^0?([0-7]{3})$/.exec(mode.trim())?.[1] ?? '000'
  const bits = (d: string): Bits => { const n = Number(d); return { r: (n & 4) !== 0, w: (n & 2) !== 0, x: (n & 1) !== 0 } }
  return { owner: bits(digits[0]), group: bits(digits[1]), other: bits(digits[2]) }
}

/** Checkbox state -> "0644" (the API pattern `^0?[0-7]{3}$`; never setuid/setgid/sticky). */
export function bitsToMode(m: ModeBits): string {
  const d = (b: Bits) => (b.r ? 4 : 0) + (b.w ? 2 : 0) + (b.x ? 1 : 0)
  return `0${d(m.owner)}${d(m.group)}${d(m.other)}`
}

export function isValidMode(mode: string): boolean {
  return /^0?[0-7]{3}$/.test(mode.trim())
}

// ── File kinds and language ──────────────────────────────────────────────────────────────────────

export type FileKind = 'folder' | 'link' | 'image' | 'archive' | 'code' | 'text' | 'file'

const IMAGE = /\.(png|jpe?g|gif|webp|svg|ico|avif|bmp)$/i
const ARCHIVE = /\.(zip|tar|tgz|tar\.gz|gz)$/i
const CODE = /\.(php|js|mjs|cjs|ts|tsx|jsx|vue|css|scss|html?|json|ya?ml|sql|sh|bash|py|rb|go|rs|xml|ini|conf|env|twig)$/i
const TEXT = /\.(txt|md|markdown|log|csv|htaccess|gitignore|editorconfig|lock)$/i

export function fileKind(e: Pick<FileEntry, 'name' | 'type'>): FileKind {
  if (e.type === 'dir') return 'folder'
  if (e.type === 'symlink') return 'link'
  if (IMAGE.test(e.name)) return 'image'
  if (ARCHIVE.test(e.name)) return 'archive'
  if (CODE.test(e.name)) return 'code'
  if (TEXT.test(e.name) || e.name.startsWith('.')) return 'text'
  return 'file'
}

export function isExtractable(name: string): boolean {
  return /\.(zip|tar|tgz|tar\.gz)$/i.test(name)
}

export type LangId = 'php' | 'javascript' | 'typescript' | 'css' | 'html' | 'json' | 'yaml' | 'markdown' | 'apache' | 'ini' | 'sql' | 'shell' | 'plain'

/** Editor language by file name (`.htaccess` has no extension, so the whole name counts). */
export function languageFor(name: string): LangId {
  const n = name.toLowerCase()
  if (n === '.htaccess' || n === '.htpasswd' || n.endsWith('.htaccess')) return 'apache'
  if (n === '.env' || n.startsWith('.env.')) return 'ini'
  const ext = n.includes('.') ? n.slice(n.lastIndexOf('.') + 1) : ''
  const map: Record<string, LangId> = {
    php: 'php', phtml: 'php', js: 'javascript', mjs: 'javascript', cjs: 'javascript', jsx: 'javascript', ts: 'typescript', tsx: 'typescript',
    css: 'css', scss: 'css', html: 'html', htm: 'html', vue: 'html', twig: 'html', json: 'json', yml: 'yaml', yaml: 'yaml', md: 'markdown', markdown: 'markdown',
    ini: 'ini', conf: 'ini', env: 'ini', sql: 'sql', sh: 'shell', bash: 'shell',
  }
  return map[ext] ?? 'plain'
}

/** Editable in the browser: a regular file below the size limit that is not obviously binary. */
export function editability(e: Pick<FileEntry, 'name' | 'type' | 'size'>, maxKB: number): 'ok' | 'too_large' | 'binary' | 'not_file' {
  if (e.type !== 'file') return 'not_file'
  const kind = fileKind(e)
  if (kind === 'archive' || (kind === 'image' && !/\.svg$/i.test(e.name))) return 'binary'
  return e.size > maxKB * 1024 ? 'too_large' : 'ok'
}

// ── Upload ───────────────────────────────────────────────────────────────────────────────────────

/** Text upload limit until the binary upload relay exists (API: UTF-8 text, at most 5 MiB). */
export const TEXT_UPLOAD_LIMIT = 5 * 1024 * 1024

export type UploadKind = 'text' | 'binary' | 'too_large'

/**
 * Decides the route of one dropped file: valid UTF-8 text up to 5 MiB goes through the content endpoint, the rest
 * needs the binary upload relay. With `bytes` (the file's content) the decision is exact, without it a guess by name/type.
 */
export function classifyUpload(f: { name: string; size: number; type?: string }, bytes?: Uint8Array): UploadKind {
  if (bytes) {
    if (f.size > TEXT_UPLOAD_LIMIT) return 'too_large'
    try { new TextDecoder('utf-8', { fatal: true }).decode(bytes) } catch { return 'binary' }
    return bytes.includes(0) ? 'binary' : 'text'
  }
  const kind = fileKind({ name: f.name, type: 'file' })
  const looksText = (f.type ?? '').startsWith('text/') || /json|xml|javascript|yaml|x-sh|php/.test(f.type ?? '') || kind === 'code' || kind === 'text'
  if (!looksText) return 'binary'
  return f.size > TEXT_UPLOAD_LIMIT ? 'too_large' : 'text'
}

// ── Save results ─────────────────────────────────────────────────────────────────────────────────

export type SaveFailure = 'conflict' | 'exists' | 'too_large' | 'denied' | 'other'

export function classifySaveError(code: string | undefined): SaveFailure {
  switch (code) {
    case 'files.conflict': return 'conflict'
    case 'files.exists': return 'exists'
    case 'files.too_large': return 'too_large'
    case 'files.path_denied': return 'denied'
    default: return 'other'
  }
}

/** Plain-language verdict for the delete dialog: folders and several paths need a plan (`plan.files_delete`). */
export function deleteNeedsPlan(entries: readonly Pick<FileEntry, 'type'>[]): boolean {
  return entries.length > 1 || entries.some((e) => e.type === 'dir')
}
