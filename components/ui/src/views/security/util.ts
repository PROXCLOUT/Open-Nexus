import { i18n } from '@/i18n'
import type { S } from '@/api/types'

/** Text for a key with parameters; the plain-language `.simple` variant is preferred for customers. Falls back to `fallback` or the key. */
export function tx(key: string, params: Record<string, unknown> = {}, simple = false, fallback?: string): string {
  const { t, te } = i18n.global
  if (simple && te(`${key}.simple`)) return t(`${key}.simple`, params)
  if (te(key)) return t(key, params)
  return fallback ?? key
}

export type CheckState = 'ok' | 'warning' | 'critical' | 'unknown' | 'exception'

/**
 * No security theater: a check only counts as `ok` with evidence and a fresh check time.
 * Anything else that claims `ok` is shown as `unknown` ("nicht geprüft").
 */
export function effectiveState(check: Pick<S['SecurityCheck'], 'status' | 'checkedAt' | 'evidence'>, freshnessMinutes: number, now = Date.now()): CheckState {
  if (check.status !== 'ok') return check.status
  const at = check.checkedAt ? Date.parse(check.checkedAt) : NaN
  if (Number.isNaN(at) || !check.evidence) return 'unknown'
  return now - at > freshnessMinutes * 60_000 ? 'unknown' : 'ok'
}

/** Layer status: `ok` only if every check is effectively `ok`; otherwise the worst state. */
export function layerState(layer: S['SecurityLayerStatus'], freshnessMinutes: number, now = Date.now()): CheckState {
  const states = layer.checks.map((c) => effectiveState(c, freshnessMinutes, now))
  if (layer.status === 'critical' || states.includes('critical')) return 'critical'
  if (layer.status === 'warning' || states.includes('warning')) return 'warning'
  if (!states.length || states.includes('unknown') || layer.status === 'unknown') return 'unknown'
  return 'ok'
}

const MODE_ORDER = ['observe', 'warn', 'enforce', 'quarantine'] as const
/** Modes that are stricter than `current` and allowed for the rule: loosening is never offered. */
export function stricterModes(current: S['RuleMode'], allowed: S['RuleMode'][]): S['RuleMode'][] {
  const at = MODE_ORDER.indexOf(current)
  return MODE_ORDER.filter((m, i) => i > at && allowed.includes(m))
}

export function recommendedActionText(a: S['RecommendedAction'], simple: boolean): string {
  const { te } = i18n.global
  if (te(a.key) || te(`${a.key}.simple`)) return tx(a.key, a.params ?? {}, simple)
  return tx(`finding.action.${a.id.replace(/\./g, '_')}`, a.params ?? {}, simple, a.id)
}
