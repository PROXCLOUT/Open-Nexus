/**
 * Pure helpers for the explorer-style file manager UI: duplicate names, symbolic permissions, icon families,
 * click selection, keyboard shortcuts and drag-and-drop rules. No Vue, no API: unit-testable.
 */
import { modeToBits, normalizePath, parentPath, rangeSelection, toggleSelection, type Bits, type FileEntry } from './filePath'

// ── Names: duplicate / unique ────────────────────────────────────────────────────────────────────

/** "a.tar.gz" -> ["a", ".tar.gz"], "readme.md" -> ["readme", ".md"], ".env" and "Makefile" have no extension. */
export function splitExt(name: string): [string, string] {
  const double = /^(.+?)(\.tar\.(?:gz|bz2|xz))$/i.exec(name)
  if (double) return [double[1], double[2]]
  const i = name.lastIndexOf('.')
  return i <= 0 || i === name.length - 1 ? [name, ''] : [name.slice(0, i), name.slice(i)]
}

/** "report.txt" -> "report - Kopie.txt" -> "report - Kopie 2.txt": the first free name among `existing`. */
export function duplicateName(name: string, existing: Iterable<string>, word = 'Kopie'): string {
  const taken = new Set(existing)
  const [base, ext] = splitExt(name)
  const esc = word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
  // Duplicating a copy continues the numbering instead of stacking "(Kopie) (Kopie)".
  const stem = base.replace(new RegExp(`\\s-\\s${esc}(?: \\d+)?$`), '')
  let candidate = `${stem} - ${word}${ext}`
  for (let n = 2; taken.has(candidate); n++) candidate = `${stem} - ${word} ${n}${ext}`
  return candidate
}

// ── Display helpers ──────────────────────────────────────────────────────────────────────────────

/** "0644" + type -> "-rw-r--r--" (d/l/- prefix); unreadable modes give "---------". */
export function modeToSymbolic(mode: string, type: FileEntry['type'] = 'file'): string {
  const b = modeToBits(mode)
  const f = (x: Bits) => `${x.r ? 'r' : '-'}${x.w ? 'w' : '-'}${x.x ? 'x' : '-'}`
  return `${type === 'dir' ? 'd' : type === 'symlink' ? 'l' : '-'}${f(b.owner)}${f(b.group)}${f(b.other)}`
}

/** Sum of the sizes of the files among `entries` (folders have no known size). */
export function totalSize(entries: readonly Pick<FileEntry, 'type' | 'size'>[]): number {
  return entries.reduce((sum, e) => sum + (e.type === 'dir' ? 0 : e.size), 0)
}

/** "vor 3 Tagen" style text via Intl; `now` is injectable for tests. */
export function relativeTime(iso: string, locale: string, now = Date.now()): string {
  const ms = Date.parse(iso)
  if (Number.isNaN(ms)) return '–'
  const rtf = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' })
  const sec = Math.round((ms - now) / 1000)
  const steps: [Intl.RelativeTimeFormatUnit, number][] = [['year', 31_536_000], ['month', 2_592_000], ['week', 604_800], ['day', 86_400], ['hour', 3600], ['minute', 60]]
  for (const [unit, s] of steps) if (Math.abs(sec) >= s) return rtf.format(Math.round(sec / s), unit)
  return rtf.format(sec, 'second')
}

export type IconKey =
  | 'folder' | 'link' | 'image' | 'archive' | 'code' | 'json' | 'shell' | 'config' | 'text' | 'sheet' | 'video' | 'audio' | 'pdf' | 'database' | 'key' | 'web' | 'file'

const ICON_RULES: [IconKey, RegExp][] = [
  ['image', /\.(png|jpe?g|gif|webp|svg|ico|avif|bmp)$/i],
  ['archive', /\.(zip|tar|tgz|tar\.gz|gz|bz2|xz|7z|rar)$/i],
  ['json', /\.(json|jsonc|map)$/i],
  ['shell', /\.(sh|bash|zsh|fish)$/i],
  ['config', /\.(ya?ml|ini|conf|cfg|toml|env|htaccess|editorconfig|gitignore|lock)$|^\.env/i],
  ['web', /\.(html?|twig|vue|css|scss|sass|less)$/i],
  ['code', /\.(php|js|mjs|cjs|ts|tsx|jsx|py|rb|go|rs|java|c|h|cpp|xml)$/i],
  ['database', /\.(sqlite3?|db|sql)$/i],
  ['sheet', /\.(csv|tsv|xlsx?|ods)$/i],
  ['video', /\.(mp4|webm|mov|mkv|avi)$/i],
  ['audio', /\.(mp3|wav|ogg|flac|m4a)$/i],
  ['pdf', /\.pdf$/i],
  ['key', /\.(pem|key|crt|cer|pub)$/i],
  ['text', /\.(txt|md|markdown|log|rst)$/i],
]

/** Icon family of an entry by type and extension (the component mapping lives next to the UI). */
export function fileIconKey(e: Pick<FileEntry, 'name' | 'type'>): IconKey {
  if (e.type === 'dir') return 'folder'
  if (e.type === 'symlink') return 'link'
  return ICON_RULES.find(([, re]) => re.test(e.name))?.[0] ?? 'file'
}

export const isImageName = (name: string) => /\.(png|jpe?g|gif|webp|svg|ico|avif|bmp)$/i.test(name)

// ── Click selection and keyboard cursor ──────────────────────────────────────────────────────────

export interface ClickResult { selected: Set<string>; anchor: string }

/** Explorer semantics: plain click = only this one, Ctrl/Cmd = toggle, Shift = range from the anchor. */
export function clickSelection(order: readonly string[], selected: ReadonlySet<string>, anchor: string | null, name: string, mods: { ctrl?: boolean; shift?: boolean }): ClickResult {
  if (mods.shift) return { selected: rangeSelection(order, anchor ?? name, name), anchor: anchor ?? name }
  if (mods.ctrl) return { selected: toggleSelection(selected, name), anchor: name }
  return { selected: new Set([name]), anchor: name }
}

/** Arrow keys: the neighbour in `order` (clamped); with no cursor the first/last entry. */
export function moveCursor(order: readonly string[], cursor: string | null, delta: number): string | null {
  if (order.length === 0) return null
  const i = cursor ? order.indexOf(cursor) : -1
  if (i < 0) return delta >= 0 ? order[0] : order[order.length - 1]
  return order[Math.min(order.length - 1, Math.max(0, i + delta))]
}

export type ShortcutAction = 'open' | 'rename' | 'delete' | 'copy' | 'cut' | 'paste' | 'duplicate' | 'selectAll' | 'up' | 'clear' | 'newFile' | 'newFolder' | 'refresh'
export interface KeyInfo { key: string; ctrl?: boolean; meta?: boolean; shift?: boolean; alt?: boolean }

/** Maps a key press in the file list to an action (null: not ours). `Ctrl` and `Cmd` are equivalent. */
export function resolveShortcut(k: KeyInfo): ShortcutAction | null {
  const mod = !!(k.ctrl || k.meta)
  const key = k.key.length === 1 ? k.key.toLowerCase() : k.key
  if (k.alt) return null
  if (mod) {
    if (k.shift) return key === 'n' ? 'newFolder' : null
    switch (key) {
      case 'a': return 'selectAll'
      case 'c': return 'copy'
      case 'x': return 'cut'
      case 'v': return 'paste'
      case 'd': return 'duplicate'
      case 'n': return 'newFile'
      default: return null
    }
  }
  switch (key) {
    case 'Enter': return 'open'
    case 'F2': return 'rename'
    case 'Delete': return 'delete'
    case 'Backspace': return 'up'
    case 'Escape': return 'clear'
    case 'F5': return 'refresh'
    default: return null
  }
}

// ── Drag and drop ────────────────────────────────────────────────────────────────────────────────

/** Can `sources` (full paths) be moved into folder `target`? Not into themselves, below themselves or where they already are. */
export function canDropInto(sources: readonly string[], target: string): boolean {
  const t = normalizePath(target)
  return sources.length > 0 && sources.every((s) => {
    const src = normalizePath(s)
    return t !== src && !t.startsWith(`${src}/`) && parentPath(src) !== t
  })
}

export const DRAG_MIME = 'application/x-nexus-files'

/** Does the drag carry files from the desktop (as opposed to our own entries)? */
export function isDesktopDrag(types: ArrayLike<string> | undefined): boolean {
  const list = Array.from(types ?? [])
  return list.includes('Files') && !list.includes(DRAG_MIME)
}
