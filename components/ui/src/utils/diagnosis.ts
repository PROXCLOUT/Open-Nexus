import { i18n } from '@/i18n'
import type { S } from '@/api/types'

/** One-sentence cause of an error state (`error_state.<state>.cause`, plain-language `.simple` variant for customers). */
export function diagnosisCause(d: S['ErrorDiagnosis'], simple: boolean): string {
  const { t, te } = i18n.global
  const key = simple && te(`${d.causeKey}.simple`) ? `${d.causeKey}.simple` : te(d.causeKey) ? d.causeKey : 'error_state.unknown.cause'
  return t(key, d.params ?? {})
}
