/** Source allowlist of the external database access (ADR-0024): client-side check before the request; the server decides again. */

export type SourceError = 'empty' | 'too_many' | 'format' | 'any' | 'range' | null
export interface ParsedSources { sources: string[]; error: SourceError; entry?: string }

/** One entry per line or separated by comma, semicolon or blank. IPv4 address or CIDR only (the cell network has no IPv6). */
export function parseSources(text: string, max: number, allowAny: boolean): ParsedSources {
  const entries = [...new Set(text.split(/[\s,;]+/).map((s) => s.trim()).filter(Boolean))]
  if (entries.length === 0) return { sources: [], error: 'empty' }
  if (entries.length > max) return { sources: entries, error: 'too_many' }
  for (const entry of entries) {
    const m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})(?:\/(\d{1,2}))?$/.exec(entry)
    if (!m) return { sources: entries, error: 'format', entry }
    const octets = m.slice(1, 5).map(Number)
    const bits = m[5] === undefined ? 32 : Number(m[5])
    if (octets.some((o) => o > 255) || bits > 32) return { sources: entries, error: 'format', entry }
    if (bits === 0) {
      if (!allowAny) return { sources: entries, error: 'any', entry }
      continue
    }
    const first = octets[0]
    if (first === 0 || first === 127 || first >= 224 || (first === 169 && octets[1] === 254)) return { sources: entries, error: 'range', entry }
  }
  return { sources: entries, error: null }
}
