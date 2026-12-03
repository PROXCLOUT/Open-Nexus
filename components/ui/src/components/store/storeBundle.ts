import type { S } from '@/api/types'

/** Export/import of store templates as one-file bundles (`opennexus-store-item`, see docs/store/export-import.md). */
export const BUNDLE_FORMAT = 'opennexus-store-item'
export const BUNDLE_VERSION = 1
export const MAX_BUNDLE_BYTES = 2 * 1024 * 1024
const ID = /^local\.[a-z0-9][a-z0-9-]{1,60}$/

export type Bundle = S['StoreItemBundle']
export type BundleProblem = 'too_large' | 'invalid_json' | 'wrong_format' | 'wrong_version' | 'bad_id'
export type ParsedBundle = { ok: true; bundle: Bundle } | { ok: false; problem: BundleProblem }
export type ImportMode = 'update' | 'new'

/** Checks a chosen file's text before anything is sent; the server validates the content again. */
export function parseBundle(text: string, size = text.length): ParsedBundle {
  if (size > MAX_BUNDLE_BYTES) return { ok: false, problem: 'too_large' }
  let data: unknown
  try { data = JSON.parse(text) } catch { return { ok: false, problem: 'invalid_json' } }
  if (typeof data !== 'object' || data === null || Array.isArray(data)) return { ok: false, problem: 'invalid_json' }
  const b = data as Record<string, unknown>
  const item = b.item
  if (b.format !== BUNDLE_FORMAT || typeof item !== 'object' || item === null || Array.isArray(item)) return { ok: false, problem: 'wrong_format' }
  if (b.formatVersion !== BUNDLE_VERSION) return { ok: false, problem: 'wrong_version' }
  const id = (b.source as { id?: unknown } | undefined)?.id
  if (typeof id !== 'string' || !ID.test(id)) return { ok: false, problem: 'bad_id' }
  return { ok: true, bundle: b as unknown as Bundle }
}

/** `local.<name>` from what a person typed (name or full id); empty when it cannot be a valid id. */
export function normalizeId(input: string): string {
  const slug = input.trim().toLowerCase().replace(/^local\./, '').normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 61).replace(/-+$/, '')
  return ID.test(`local.${slug}`) ? `local.${slug}` : ''
}

/** A free-looking default for "import as a new item". */
export const suggestId = (id: string): string => normalizeId(`${id.replace(/^local\./, '').slice(0, 54)}-kopie`)

/** Body of `POST /system/store/items/import`: the bundle plus the decision. */
export function importBody(bundle: Bundle, mode: ImportMode, newId: string, dryRun = false): Bundle {
  return { ...bundle, mode, ...(mode === 'new' && newId ? { newId } : {}), ...(dryRun ? { dryRun: true } : {}) }
}

/** Mode and target after the preview: an existing id defaults to "update the draft", a free one is simply created. */
export const defaultMode = (exists: boolean): ImportMode => (exists ? 'update' : 'new')

export const exportFileName = (id: string, version: string): string => `${id}-${version}.opennexus-store.json`

/** Saves text as a file download in the browser. */
export function saveFile(name: string, text: string): void {
  const url = URL.createObjectURL(new Blob([text], { type: 'application/json' }))
  const a = Object.assign(document.createElement('a'), { href: url, download: name })
  a.click()
  URL.revokeObjectURL(url)
}
