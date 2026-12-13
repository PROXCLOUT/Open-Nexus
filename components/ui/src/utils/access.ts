import type { components } from '@/api/schema'

/** Access switches of a subscription (plan default, overridable per subscription): contract `AccessSwitches`. */
export type AccessSwitches = Partial<components['schemas']['AccessSwitches']>
export type AccessOverrides = components['schemas']['AccessOverrides']
export const ACCESS_KEYS = ['ssh', 'files', 'terminal', 'cron', 'externalDatabase', 'externalDatabaseAny', 'privateGit'] as const
export type AccessKey = (typeof ACCESS_KEYS)[number]

/** Switches that are OFF unless an operator turns them on (ADR-0024: databases are reachable locally only). */
export const OFF_BY_DEFAULT: readonly AccessKey[] = ['externalDatabase', 'externalDatabaseAny', 'privateGit']
export const accessDefault = (key: AccessKey): boolean => !OFF_BY_DEFAULT.includes(key)

/** Missing switches count as on (older servers, plans without the field), except the ones that are off by default; operators are never restricted by the server. */
export function accessAllowed(flags: AccessSwitches | null | undefined, key: AccessKey, operator = false): boolean {
  if (OFF_BY_DEFAULT.includes(key)) return flags?.[key] === true // the operator's permission is never assumed, not even for operators
  return operator || flags?.[key] !== false
}

/** State of one override: `inherit` follows the plan. */
export type OverrideState = 'inherit' | 'on' | 'off'

export function overrideState(o: AccessOverrides | null | undefined, key: AccessKey): OverrideState {
  const v = o?.[key]
  return v === true ? 'on' : v === false ? 'off' : 'inherit'
}

/** Form state -> request body (`null` = follow the plan). */
export function overridesBody(state: Record<AccessKey, OverrideState>): AccessOverrides {
  const pick = (s: OverrideState) => (s === 'on' ? true : s === 'off' ? false : null)
  return Object.fromEntries(ACCESS_KEYS.map((k) => [k, pick(state[k])])) as AccessOverrides
}
