/** Helpers of the web server settings form (same rules as the control plane and nexusd: the server is the authority, this only gives early feedback). */

export const HEADER_PRESETS: Record<string, Record<string, string>> = {
  none: {},
  security: {
    'X-Content-Type-Options': 'nosniff', 'X-Frame-Options': 'SAMEORIGIN', 'Referrer-Policy': 'strict-origin-when-cross-origin', 'Permissions-Policy': 'camera=(), microphone=(), geolocation=()',
  },
  security_hsts: {
    'X-Content-Type-Options': 'nosniff', 'X-Frame-Options': 'SAMEORIGIN', 'Referrer-Policy': 'strict-origin-when-cross-origin', 'Permissions-Policy': 'camera=(), microphone=(), geolocation=()', 'Strict-Transport-Security': 'max-age=31536000',
  },
}
export const CACHE_SECONDS = [0, 3600, 86400, 604800, 2592000] as const

/** Where the site is served from: `/srv/project/www` plus the start directory (`.` = `www` itself). */
export function documentRootPath(root: string): string {
  return '/srv/project/www' + (root === '.' || root === '' ? '' : '/' + root)
}

export type ListResult = { ok: true; list: string[] } | { ok: false; bad: string }

function ipOk(entry: string): boolean {
  const [ip, prefix, ...rest] = entry.split('/')
  if (rest.length > 0) return false
  const v4 = /^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/.test(ip)
  const v6 = !v4 && /^[0-9a-fA-F:]+$/.test(ip) && ip.includes(':') && ip.split(':').length <= 8 && !/:::/.test(ip)
  if (!v4 && !v6) return false
  if (prefix === undefined) return true
  return /^\d{1,3}$/.test(prefix) && Number(prefix) <= (v4 ? 32 : 128)
}

/** One address or range per line (commas and blanks also separate). */
export function parseIpList(text: string): ListResult {
  const list = [...new Set(text.split(/[\s,;]+/).map((x) => x.trim()).filter(Boolean))]
  const bad = list.find((x) => !ipOk(x))
  if (bad !== undefined) return { ok: false, bad }
  return list.length > 100 ? { ok: false, bad: list[100] } : { ok: true, list }
}

const FORBIDDEN = new Set(['host', 'content-length', 'transfer-encoding', 'connection', 'upgrade', 'set-cookie', 'content-type', 'content-encoding', 'location', 'www-authenticate', 'authorization', 'retry-after', 'trailer', 'te', 'keep-alive'])

export type HeadersResult = { ok: true; headers: Record<string, string> } | { ok: false; line: number; problem: 'format' | 'name' | 'value' | 'count' }

/** One `Name: Wert` per line. */
export function parseHeaders(text: string): HeadersResult {
  const headers: Record<string, string> = {}
  const lines = text.split(/\r?\n/)
  for (let i = 0; i < lines.length; i++) {
    const raw = lines[i].trim()
    if (raw === '') continue
    const at = raw.indexOf(':')
    if (at < 1) return { ok: false, line: i + 1, problem: 'format' }
    const name = raw.slice(0, at).trim()
    const value = raw.slice(at + 1).trim()
    if (!/^[A-Za-z][A-Za-z0-9-]{0,63}$/.test(name) || FORBIDDEN.has(name.toLowerCase()) || name.toLowerCase().startsWith('x-nexus')) return { ok: false, line: i + 1, problem: 'name' }
    if (value.length > 512 || !/^[\x20-\x7e]*$/.test(value) || /[{}]/.test(value)) return { ok: false, line: i + 1, problem: 'value' }
    headers[name] = value
  }
  return Object.keys(headers).length > 20 ? { ok: false, line: 0, problem: 'count' } : { ok: true, headers }
}

export const formatHeaders = (h: Record<string, string> | undefined): string => Object.entries(h ?? {}).map(([k, v]) => `${k}: ${v}`).join('\n')

/** Error page: a file in the start directory (`404.html`, `errors/500.html`). Empty = none. */
export function errorPageOk(path: string): boolean {
  const p = path.replace(/^\/+/, '')
  return p === '' || (/^[A-Za-z0-9][A-Za-z0-9._/-]{0,199}\.(html|htm|txt)$/.test(p) && !p.includes('..') && !p.includes('//'))
}
