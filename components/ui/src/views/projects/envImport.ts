/** `.env` paste import of the shared variables: parsing and checks (the server repeats every check; this gives the preview). */

export const ENV_KEY = /^[A-Z][A-Z0-9_]{0,127}$/
const RESERVED = new Set(['DATABASE_URL', 'PATH', 'HOME', 'USER', 'SHELL', 'PWD', 'HOSTNAME', 'PORT', 'IFS', 'PHPRC', 'PHP_INI_SCAN_DIR', 'TERM', 'LANG'])
const RESERVED_PREFIXES = ['DB_', 'NEXUS_', 'OPENNEXUS_', 'LD_']

export type EnvProblem = 'invalid' | 'reserved' | 'duplicate' | 'length' | null

/** Why a name cannot be used for a shared variable. */
export function keyProblem(key: string): EnvProblem {
  if (!ENV_KEY.test(key)) return 'invalid'
  if (RESERVED.has(key) || RESERVED_PREFIXES.some((p) => key.startsWith(p))) return 'reserved'
  return null
}

export interface ParsedLine { line: number; key: string; value: string; problem: EnvProblem }

function unquote(raw: string): string {
  const q = raw[0]
  if (q === '"' && raw.endsWith('"') && raw.length >= 2) {
    return raw.slice(1, -1).replace(/\\(n|r|t|"|\\)/g, (_m, c: string) => ({ n: '\n', r: '\r', t: '\t', '"': '"', '\\': '\\' })[c] as string)
  }
  if (q === "'" && raw.endsWith("'") && raw.length >= 2) return raw.slice(1, -1)
  return raw.replace(/\s+#.*$/, '') // unquoted: a trailing " # comment" is not part of the value
}

/** Parses `KEY=value` lines: comments, blank lines and a leading `export` are skipped, values may be quoted. Later duplicates are marked. */
export function parseDotenv(text: string): ParsedLine[] {
  const out: ParsedLine[] = []
  const seen = new Set<string>()
  text.split(/\r?\n/).forEach((rawLine, i) => {
    const line = rawLine.trim()
    if (line === '' || line.startsWith('#')) return
    const m = /^(?:export\s+)?([^=\s]+)\s*=\s*(.*)$/.exec(line)
    if (!m) { out.push({ line: i + 1, key: line.slice(0, 40), value: '', problem: 'invalid' }); return }
    const value = unquote(m[2].trim())
    let problem: EnvProblem = keyProblem(m[1])
    if (problem === null && value.length > 8192) problem = 'length'
    if (problem === null && seen.has(m[1])) problem = 'duplicate'
    seen.add(m[1])
    out.push({ line: i + 1, key: m[1], value, problem })
  })
  return out
}

export type ImportAction = 'new' | 'changed' | 'same' | 'secret'

/** What the import does with a valid line, given what exists: plain equal values are skipped, secrets are always replaced. */
export function importAction(item: ParsedLine, existing: { key: string; value?: string | null; secret: boolean }[]): ImportAction {
  const cur = existing.find((e) => e.key === item.key)
  if (!cur) return 'new'
  if (cur.secret) return 'secret'
  return cur.value === item.value ? 'same' : 'changed'
}
