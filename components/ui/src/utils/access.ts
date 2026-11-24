import type { components } from '@/api/schema'

/** Access switches of a subscription (plan default, overridable per subscription): contract `AccessSwitches`. */
export type AccessSwitches = Partial<components['schemas']['AccessSwitches']>
export type AccessOverrides = components['schemas']['AccessOverrides']
export const ACCESS_KEYS = ['ssh', 'files', 'terminal', 'cron'] as const
export type AccessKey = (typeof ACCESS_KEYS)[number]

/** Missing switches count as on (older servers, plans without the field); operators are never restricted by the server. */
export function accessAllowed(flags: AccessSwitches | null | undefined, key: AccessKey, operator = false): boolean {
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
  return { ssh: pick(state.ssh), files: pick(state.files), terminal: pick(state.terminal), cron: pick(state.cron) }
}
