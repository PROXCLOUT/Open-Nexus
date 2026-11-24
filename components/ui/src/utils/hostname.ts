/** Hostname helpers for the domain dialogs (rename, DNS names). Umlauts become Punycode (IDN), like the API expects. */

export type HostnameProblem = 'empty' | 'invalid' | 'label_length' | 'too_long' | 'single_label' | 'numeric_tld' | 'same'

/** Lower case, no scheme/path/port/trailing dot; IDN to Punycode (`bücher.de` -> `xn--bcher-kva.de`). Returns '' when nothing usable is left. */
export function normalizeHostname(input: string): string {
  let h = input.trim().toLowerCase()
  h = h.replace(/^[a-z][a-z0-9+.-]*:\/\//, '').replace(/[/?#].*$/, '').replace(/:\d+$/, '').replace(/\.$/, '')
  if (!h) return ''
  try { return new URL(`http://${h}`).hostname.replace(/\.$/, '') } catch { return h }
}

/** True when the input contains non-ASCII letters, i.e. normalising converts it. */
export const isIdn = (input: string): boolean => /[^\x00-\x7f]/.test(input)

/** Why a (normalised) hostname is not acceptable, or null. `current` = the hostname being replaced. */
export function hostnameProblem(host: string, current?: string): HostnameProblem | null {
  if (!host) return 'empty'
  if (current && host === current) return 'same'
  if (host.length > 253) return 'too_long'
  const labels = host.split('.')
  if (labels.some((l) => l.length === 0 || l.length > 63)) return labels.some((l) => l.length > 63) ? 'label_length' : 'invalid'
  if (!labels.every((l) => /^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/.test(l))) return 'invalid'
  if (labels.length < 2) return 'single_label'
  if (/^\d+$/.test(labels[labels.length - 1])) return 'numeric_tld'
  return null
}

/** Body of `POST /domains/{id}/rename` (`confirm: false` returns the plan, `true` starts the job). */
export function renameBody(hostname: string, redirectDays: number, confirm: boolean) {
  return { hostname, redirectDays: Math.min(365, Math.max(0, Math.round(redirectDays))), confirm }
}
