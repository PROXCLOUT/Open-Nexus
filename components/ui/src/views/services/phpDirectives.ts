import type { S } from '@/api/types'

/**
 * PHP directives as the settings table shows them (service and system level): grouped like Plesk, a request body built from the edited rows,
 * and a strict parser for "Zusätzliche Direktiven" (only keys of the allowlist, typed like the table rows).
 */
export type PhpDirective = S['PhpDirective']
export type Scalar = string | number | boolean | null
export type FormValue = string | boolean

/** Plesk-like groups; the ids are the `id` of `PhpDirective`. Every allowlisted directive is in exactly one group. */
export const PHP_GROUPS = [
  {
    id: 'performance',
    ids: [
      'memoryLimit', 'maxExecutionTime', 'advanced.max_input_time', 'maxInputVars', 'postMaxSize', 'uploadMaxFilesize', 'advanced.max_file_uploads',
      'opcache.enabled', 'opcache.validateTimestamps', 'opcacheMemoryConsumption', 'advanced.realpath_cache_size', 'advanced.realpath_cache_ttl',
      'allowUrlFopen', 'sessionGcMaxlifetime', 'advanced.session.use_strict_mode', 'advanced.session.cookie_samesite',
    ],
  },
  {
    id: 'general',
    ids: ['displayErrors', 'advanced.log_errors', 'errorReporting', 'dateTimezone', 'advanced.short_open_tag', 'advanced.default_charset', 'advanced.output_buffering', 'advanced.zlib.output_compression'],
  },
] as const

/** Shown, never changed here: the platform fixes them (`disable_functions` has its own append-only list below the table) */
export const SHOW_ONLY = ['disable_functions', 'open_basedir'] as const

/** Group rows in table order; a directive the API adds later and this table does not know ends up in "general" so it is never lost. */
export function groupRows(directives: readonly PhpDirective[]): { id: string; rows: PhpDirective[] }[] {
  const byId = new Map(directives.map((d) => [d.id, d]))
  const known = new Set<string>(PHP_GROUPS.flatMap((g) => g.ids))
  return PHP_GROUPS.map((g) => ({
    id: g.id,
    rows: [...g.ids.map((id) => byId.get(id)).filter((d): d is PhpDirective => !!d), ...(g.id === 'general' ? directives.filter((d) => !known.has(d.id)) : [])],
  }))
}

/** Text of a value for an input (booleans are switches and stay booleans) */
export const asField = (d: PhpDirective, v: Scalar | undefined): FormValue => (d.type === 'bool' ? v === true || v === '1' || v === 1 : String(v ?? ''))

/** Typed value for the request: the types of `PhpSettingsInput` */
export function typed(d: PhpDirective, v: FormValue): string | number | boolean {
  return d.type === 'bool' ? v === true || v === '1' : d.type === 'int' ? Number(v) : String(v)
}

export const sameValue = (a: unknown, b: unknown): boolean => String(a) === String(b)

export interface RowState {
  /** directive id -> edited field value */
  values: Record<string, FormValue>
  /** ids that follow the system default ("Standard verwenden"), `extensions` included */
  inherit: string[]
}

/**
 * Request body (`PhpSettingsInput` without `confirm`) from the edited rows: only what differs from the loaded state. A directive that leaves
 * "Standard verwenden" always sends its value (so the plan shows what the service then pins); `inherit` is sent whenever the list changed.
 */
export function directiveBody(directives: readonly PhpDirective[], state: RowState, loaded: { inherit: readonly string[]; advanced?: Record<string, unknown> | null }): Record<string, unknown> {
  const b: Record<string, unknown> = {}
  const adv: Record<string, string | number | boolean> = {}
  for (const [k, v] of Object.entries(loaded.advanced ?? {})) adv[k] = v as string | number | boolean
  let advChanged = false
  for (const d of directives) {
    if (state.inherit.includes(d.id)) continue
    const now = state.values[d.id]
    const wasInherited = loaded.inherit.includes(d.id)
    if (!wasInherited && sameValue(now, asField(d, d.value))) continue
    const value = typed(d, now)
    if (d.group === 'advanced') {
      adv[d.ini] = value
      advChanged = true
    } else if (d.id === 'opcache.enabled') {
      b.opcache = { ...(b.opcache as object), enabled: value }
    } else if (d.id === 'opcache.validateTimestamps') {
      b.opcache = { ...(b.opcache as object), validateTimestamps: value }
    } else {
      b[d.id] = value
    }
  }
  // an inherited advanced key must not stay in the map as an own value
  for (const d of directives) if (d.group === 'advanced' && state.inherit.includes(d.id) && d.ini in adv) { delete adv[d.ini]; advChanged = true }
  if (advChanged) b.advanced = adv
  const was = [...loaded.inherit].sort().join()
  if ([...state.inherit].sort().join() !== was) b.inherit = [...state.inherit].sort()
  return b
}

export interface ExtraProblem { line: number; key: string; reason: 'unknown' | 'format' | 'value' }
export interface ExtraResult { entries: { id: string; value: FormValue }[]; problems: ExtraProblem[] }

const ON = ['1', 'on', 'true', 'yes']
const OFF = ['0', 'off', 'false', 'no', '']

/**
 * "Zusätzliche Direktiven": `key = value` per line (`;` and `#` start a comment). Only the ini keys of the table are accepted; anything else
 * (`open_basedir`, `auto_prepend_file`, `extension=...`) is reported per line and never sent. The server validates the values again.
 */
export function parseExtraDirectives(text: string, directives: readonly PhpDirective[]): ExtraResult {
  const byIni = new Map(directives.map((d) => [d.ini, d]))
  const out: ExtraResult = { entries: [], problems: [] }
  text.split(/\r?\n/).forEach((raw, i) => {
    const line = raw.trim()
    if (line === '' || line.startsWith(';') || line.startsWith('#') || line.startsWith('[')) return
    const eq = line.indexOf('=')
    if (eq < 1) { out.problems.push({ line: i + 1, key: line.slice(0, 40), reason: 'format' }); return }
    const key = line.slice(0, eq).trim().toLowerCase()
    const d = byIni.get(key) ?? byIni.get(line.slice(0, eq).trim())
    if (!d) { out.problems.push({ line: i + 1, key: key.slice(0, 60), reason: 'unknown' }); return }
    let value = line.slice(eq + 1).trim()
    if (/^(".*"|'.*')$/.test(value)) value = value.slice(1, -1)
    if (d.type === 'bool') {
      const v = value.toLowerCase()
      if (!ON.includes(v) && !OFF.includes(v)) { out.problems.push({ line: i + 1, key, reason: 'value' }); return }
      out.entries.push({ id: d.id, value: ON.includes(v) })
      return
    }
    if (d.type === 'int' && !/^-?[0-9]{1,6}$/.test(value)) { out.problems.push({ line: i + 1, key, reason: 'value' }); return }
    if (d.type === 'enum' && !(d.options ?? []).includes(value)) { out.problems.push({ line: i + 1, key, reason: 'value' }); return }
    out.entries.push({ id: d.id, value })
  })
  return out
}

/** System defaults (`PUT /system/php/settings`, `directiveDefaults`): only values that differ from the built-in one, typed like the table rows. */
export function defaultsBody(directives: readonly PhpDirective[], values: Record<string, FormValue>): Record<string, string | number | boolean> {
  const out: Record<string, string | number | boolean> = {}
  for (const d of directives) {
    const now = values[d.id]
    if (now === undefined || sameValue(now, asField(d, d.builtin))) continue
    out[d.id] = typed(d, now)
  }
  return out
}
