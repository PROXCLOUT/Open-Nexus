import type { ComposeStack, Plan, StackInspection, StackKey, StackRevision, StackRuntimeStatus, StackVariable, StackVariablesView } from '@/api/types'

/** Pure logic of the operator module "Stacks" (ADR-0030): readiness, error reading, variables, input checks. No network, no DOM. */

export const STACK_STATUSES = ['draft', 'deploying', 'online', 'stopped', 'error', 'deleting'] as const
export const STACK_TABS = ['overview', 'services', 'variables', 'domains', 'network', 'volumes', 'logs', 'history', 'key'] as const
export type StackTab = (typeof STACK_TABS)[number]

/** The 12 hex digits shown for a commit */
export const shortCommit = (commit?: string | null): string => (commit ? commit.slice(0, 12) : '')

/** A stack that a job is working on: nothing else may start (the server answers 409 stack.busy) */
export const isBusy = (stack: Pick<ComposeStack, 'status'>): boolean => stack.status === 'deploying' || stack.status === 'deleting'

// --- Errors of jobs and revisions ------------------------------------------------------------------------------------------------------------------

export interface StackErrorInfo {
  code: string
  params: Record<string, unknown>
  /** Images that are not approved on the server (`stack.image_not_approved`), one per entry */
  images: string[]
  /** The exact command for the server (`stack.not_approved`, `stack.image_not_approved`) */
  command: string
  /** Missing variables (`stack.variables_missing`), `service.NAME` */
  variables: string[]
}

const asList = (v: unknown): string[] => (Array.isArray(v) ? v.map(String) : typeof v === 'string' && v !== '' ? v.split(',').map((x) => x.trim()).filter(Boolean) : [])

/** Reads `{code, params, images}` of `Stack.diagnosis`, `StackRevision.error` or `Job.error`; null when there is no error. */
export function stackError(raw: unknown): StackErrorInfo | null {
  if (!raw || typeof raw !== 'object') return null
  const r = raw as { code?: unknown; params?: unknown; images?: unknown }
  if (typeof r.code !== 'string' || r.code === '') return null
  const params = r.params && typeof r.params === 'object' ? { ...(r.params as Record<string, unknown>) } : {}
  const images = asList(r.images).length ? asList(r.images) : asList(params.images)
  if (images.length && params.images === undefined) params.images = images.join(', ')
  if (images.length && params.count === undefined) params.count = images.length
  return { code: r.code, params, images, command: typeof params.command === 'string' ? params.command : '', variables: asList(params.variables) }
}

/** The error codes that carry an exact command for the server */
export const COMMAND_CODES = ['stack.not_approved', 'stack.image_not_approved']

// --- Readiness checklist ---------------------------------------------------------------------------------------------------------------------------

export type CheckId = 'key' | 'approved' | 'inspected' | 'violations' | 'variables' | 'images' | 'route'
export interface Check { id: CheckId; ok: boolean; /** nothing known yet (the server answered nothing) */ unknown?: boolean; count?: number; items?: string[] }

/** The checklist before a deploy; `approval` is the state from `GET /stacks/{id}/key` (not part of `readiness`). */
export function readinessChecks(stack: ComposeStack, approval?: StackKey['approval']['state']): Check[] {
  const r = stack.readiness
  return [
    { id: 'key', ok: !!r?.key },
    { id: 'approved', ok: approval === 'approved', unknown: approval === undefined || approval === 'unknown' },
    { id: 'inspected', ok: !!r?.inspected },
    { id: 'violations', ok: !!r?.inspected && (r?.violations ?? 0) === 0, count: r?.violations ?? 0, unknown: !r?.inspected },
    { id: 'variables', ok: !!r?.inspected && (r?.missingVariables.length ?? 0) === 0, items: r?.missingVariables ?? [], unknown: !r?.inspected },
    { id: 'images', ok: !!r?.inspected && (r?.unapprovedImages.length ?? 0) === 0, items: r?.unapprovedImages ?? [], unknown: !r?.inspected },
    { id: 'route', ok: !!r?.route },
  ]
}

/** Deploy needs the server's `ready` and no job in flight; the plan names the rest */
export const canDeploy = (stack: ComposeStack): boolean => !!stack.readiness?.ready && !isBusy(stack)

/** The three steps of a new stack: key in GitHub (cannot be seen from here), approval on the server, inspect the ref */
export function guideSteps(stack: ComposeStack, approval?: StackKey['approval']['state']): { id: 'github' | 'approve' | 'inspect'; done: boolean }[] {
  const approved = approval === 'approved' || !!stack.currentRevision
  return [
    { id: 'github', done: approved || !!stack.readiness?.inspected },
    { id: 'approve', done: approved },
    { id: 'inspect', done: !!stack.readiness?.inspected },
  ]
}

// --- Inspection ------------------------------------------------------------------------------------------------------------------------------------

/** Warnings of the inspection that have a German explanation; unknown ones are shown as they are */
export const KNOWN_WARNINGS = ['env_file_in_repo', 'dotenv_in_repo', 'ignored_keys'] as const
export const warningKey = (w: string): string => ((KNOWN_WARNINGS as readonly string[]).includes(w) ? `stacks.warning.${w}` : '')

/** Services that expose ports (candidates for the one routed service) */
export function routeChoices(inspection?: StackInspection | null): { service: string; ports: number[] }[] {
  return (inspection?.services ?? []).filter((s) => (s.ports?.length ?? 0) > 0).map((s) => ({ service: s.name, ports: [...(s.ports ?? [])].sort((a, b) => a - b) }))
}

/** Violations grouped to `rule: where, where` for the list */
export function violationLines(inspection?: StackInspection | null): { rule: string; where: string[] }[] {
  const by = new Map<string, string[]>()
  for (const v of inspection?.violations ?? []) {
    const rule = v.rule ?? 'unknown'
    const where = [v.service, v.path].filter(Boolean).join(' ')
    by.set(rule, [...(by.get(rule) ?? []), ...(where ? [where] : [])])
  }
  return [...by.entries()].map(([rule, where]) => ({ rule, where }))
}

/** The `sudo opennexus images approve` command is only offered while images are unapproved */
export const unapprovedImages = (inspection?: StackInspection | null): StackInspection['images'] => (inspection?.images ?? []).filter((i) => !i.approved)

// --- Input checks (the server has the last word) ---------------------------------------------------------------------------------------------------

const REPO = /^(?:ssh:\/\/git@github\.com\/|git@github\.com:)[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+?(?:\.git)?$/
export const repoProblem = (repo: string): 'empty' | 'invalid' | null => (repo.trim() === '' ? 'empty' : REPO.test(repo.trim()) ? null : 'invalid')

/** Branch, `refs/heads/x`, tag pattern `refs/tags/v*` or a commit: exactly one rule, no spaces */
export function refProblem(ref: string): 'empty' | 'invalid' | null {
  const r = ref.trim()
  if (r === '') return 'empty'
  return /^[A-Za-z0-9._/*+-]+$/.test(r) && !r.includes('..') && !r.startsWith('/') && !r.endsWith('/') ? null : 'invalid'
}

/** `host:port`, exact names, never a wildcard, never port 25 */
export function egressProblem(entry: string): 'format' | 'wildcard' | 'port25' | null {
  const e = entry.trim()
  if (e.includes('*')) return 'wildcard'
  const m = /^([A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*):(\d{1,5})$/.exec(e)
  if (!m) return 'format'
  const port = Number(m[5])
  if (port < 1 || port > 65535) return 'format'
  return port === 25 ? 'port25' : null
}

/** Hosts for the build (80/443): plain names only */
export const hostProblem = (entry: string): 'format' | 'wildcard' | null => (entry.includes('*') ? 'wildcard' : /^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+$/.test(entry.trim()) ? null : 'format')

/** One entry per line (or comma), trimmed, no empty ones, no duplicates */
export function parseLines(text: string): string[] {
  return [...new Set(text.split(/[\n,]+/).map((x) => x.trim()).filter(Boolean))]
}

export interface Limits { cpu: number; memoryMB: number; diskGB: number }
export type LimitProblem = 'cpu' | 'memoryMB' | 'diskGB'
const within = (n: number, lo: number, hi: number) => Number.isInteger(n) && n >= lo && n <= hi
/** Limits of the contract: cpu 1-64, memory 64-262144 MB, disk 1-16384 GB */
export function limitProblems(l: Limits): LimitProblem[] {
  return ([['cpu', 1, 64], ['memoryMB', 64, 262144], ['diskGB', 1, 16384]] as const).filter(([k, lo, hi]) => !within(l[k], lo, hi)).map(([k]) => k)
}
export const volumeSizeValid = (gb: number): boolean => within(gb, 1, 4096)

// --- Variables -------------------------------------------------------------------------------------------------------------------------------------

export const VARIABLE_NAME = /^[A-Za-z_][A-Za-z0-9_]*$/
export const variableNameValid = (name: string): boolean => name.length >= 1 && name.length <= 64 && VARIABLE_NAME.test(name)

export interface VariableRow { service: string; name: string; secret: boolean; /** Never set for a secret */ value: string | null; /** the Compose file needs it (`${NAME}` without a default) */ required: boolean; set: boolean; missing: boolean; updatedAt?: string }

/** Rows of one service: the stored variables plus the required ones that are still missing; missing ones first, then by name */
export function variableRows(view: StackVariablesView | undefined, service: string): VariableRow[] {
  if (!view) return []
  const required = view.required.filter((r) => r.service === service)
  const rows = new Map<string, VariableRow>()
  for (const v of view.items.filter((i: StackVariable) => i.service === service)) {
    rows.set(v.name, { service, name: v.name, secret: v.secret, value: v.secret ? null : v.value, required: required.some((r) => r.name === v.name), set: true, missing: false, updatedAt: v.updatedAt })
  }
  for (const r of required) if (!rows.has(r.name)) rows.set(r.name, { service, name: r.name, secret: false, value: null, required: true, set: r.set, missing: !r.set })
  return [...rows.values()].sort((a, b) => Number(b.missing) - Number(a.missing) || a.name.localeCompare(b.name))
}

/** Services shown on the variables tab: all of the file (or the config) */
export const variableServices = (view: StackVariablesView | undefined, stack?: ComposeStack): string[] => (view?.services.length ? view.services : Object.keys(stack?.config?.services ?? {}))

export const IMPORT_REASONS = ['syntax', 'name', 'value', 'duplicate', 'exists'] as const

// --- Runtime status --------------------------------------------------------------------------------------------------------------------------------

export function serviceStates(status?: StackRuntimeStatus): Record<string, { state: string; health: string; restarts: number }> {
  return Object.fromEntries((status?.services ?? []).map((s) => [s.name, { state: s.state, health: s.health, restarts: s.restarts }]))
}

// --- Revisions and plans ---------------------------------------------------------------------------------------------------------------------------

export const revisionActor = (r: Pick<StackRevision, 'actor'>): string => r.actor ?? ''

/** `plan.stack_rollback` is also the text of the store stack install (no parameters); a rollback step carries `number` and gets its own text */
export function relabelRollback(plan: Plan): Plan {
  return { ...plan, steps: plan.steps.map((s) => (s.key === 'plan.stack_rollback' && s.params && 'number' in s.params ? { ...s, key: 'plan.stack_revision_rollback' } : s)) }
}

/** Deleting with `purgeData` needs the name of the stack typed in */
export const deleteConfirmed = (purge: boolean, typed: string, name: string): boolean => !purge || typed.trim() === name

export const revokeCommand = (stackId: string): string => `sudo opennexus stacks revoke ${stackId}`

/** Server domains: a calm text for "no ready server domain" (`422 serverdomain.not_available`) instead of an error */
export const isNoServerDomain = (code: string | undefined): boolean => code === 'serverdomain.not_available'
