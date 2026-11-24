import { hostnameProblem, normalizeHostname } from './hostname'
import type { S } from '@/api/types'

/** DNS record forms: validation and conversion per record type (A/AAAA IP, CNAME, MX priority, TXT quoting, SRV, CAA). */

export type DnsType = S['DnsRecordType']
export type CaaTag = 'issue' | 'issuewild' | 'iodef'

/** Types shown to everybody; the rest sits under "Erweitert" (always visible for technical users). */
export const COMMON_TYPES: DnsType[] = ['A', 'AAAA', 'CNAME', 'MX', 'TXT']
export const ADVANCED_TYPES: DnsType[] = ['SRV', 'CAA', 'NS']
export const ALL_TYPES: DnsType[] = [...COMMON_TYPES, ...ADVANCED_TYPES]

export interface DnsForm {
  type: DnsType
  name: string
  value: string
  ttl: string
  priority: string
  weight: string
  port: string
  proxied: boolean
  comment: string
  caaTag: CaaTag
  caaValue: string
}

/** Field -> error code; the text is `dns.err.<code>`. Empty object = valid. */
export type DnsErrors = Partial<Record<'name' | 'value' | 'ttl' | 'priority' | 'weight' | 'port' | 'caaValue', string>>

export const emptyForm = (type: DnsType = 'A'): DnsForm => ({ type, name: '', value: '', ttl: '', priority: '', weight: '', port: '', proxied: false, comment: '', caaTag: 'issue', caaValue: '' })

export function isIPv4(v: string): boolean {
  const parts = v.split('.')
  return parts.length === 4 && parts.every((p) => /^\d{1,3}$/.test(p) && Number(p) <= 255 && String(Number(p)) === p)
}

export function isIPv6(v: string): boolean {
  if (!/^[0-9a-fA-F:.]+$/.test(v) || v.includes(':::')) return false
  const dbl = v.split('::')
  if (dbl.length > 2) return false
  let tail4 = false
  const groups = (s: string) => (s === '' ? [] : s.split(':'))
  const all = dbl.flatMap(groups)
  if (all.length && all[all.length - 1].includes('.')) {
    if (!isIPv4(all[all.length - 1])) return false
    tail4 = true
  }
  const hex = tail4 ? all.slice(0, -1) : all
  if (!hex.every((g) => /^[0-9a-fA-F]{1,4}$/.test(g))) return false
  const count = hex.length + (tail4 ? 2 : 0)
  return dbl.length === 2 ? count < 8 : count === 8 && !v.startsWith(':') && !v.endsWith(':')
}

/** TXT values need no quotes in the form: pasted `"a" "b"` or `"a"` is reduced to the text itself. */
export function stripTxtQuotes(v: string): string {
  const t = v.trim()
  if (/^"[^"]*"(\s+"[^"]*")+$/.test(t)) return t.slice(1, -1).replace(/"\s+"/g, '')
  const m = /^"(.*)"$/s.exec(t)
  return m ? m[1] : t
}

const intIn = (s: string, min: number, max: number) => /^\d+$/.test(s.trim()) && Number(s) >= min && Number(s) <= max
const host = (v: string) => hostnameProblem(normalizeHostname(v)) === null

export function validateRecord(f: DnsForm): DnsErrors {
  const e: DnsErrors = {}
  const name = f.name.trim().toLowerCase()
  if (!name) e.name = 'name_empty'
  else if (name !== '@' && (name.length > 253 || !/^(\*\.)?[a-z0-9_]([a-z0-9_.-]*[a-z0-9_])?$/.test(name) || name.split('.').some((l) => l.length === 0 || l.length > 63))) e.name = 'name_invalid'
  else if (f.type === 'CNAME' && name === '@') e.name = 'cname_apex'
  else if (f.type === 'SRV' && !/^_[a-z0-9-]+\._[a-z0-9-]+(\..+)?$/.test(name)) e.name = 'srv_name'

  const v = f.value.trim()
  switch (f.type) {
    case 'A': if (!isIPv4(v)) e.value = 'ipv4'; break
    case 'AAAA': if (!isIPv6(v)) e.value = 'ipv6'; break
    case 'CNAME': case 'NS': if (!host(v)) e.value = 'host'; break
    case 'MX': if (!host(v)) e.value = 'host'; break
    case 'SRV': if (!host(v)) e.value = 'host'; break
    case 'TXT': {
      const txt = stripTxtQuotes(v)
      if (!txt) e.value = 'txt_empty'
      else if (txt.length > 2000) e.value = 'txt_long'
      break
    }
    case 'CAA': {
      const c = f.caaValue.trim()
      if (!c || c.includes('"')) e.caaValue = 'caa_value'
      break
    }
  }
  if (f.type === 'MX' || f.type === 'SRV') { if (!intIn(f.priority, 0, 65535)) e.priority = 'priority' }
  if (f.type === 'SRV') {
    if (!intIn(f.weight, 0, 65535)) e.weight = 'weight'
    if (!intIn(f.port, 1, 65535)) e.port = 'port'
  }
  if (f.ttl.trim() && !intIn(f.ttl, 30, 86400)) e.ttl = 'ttl'
  return e
}

const num = (s: string) => (s.trim() === '' ? null : Number(s))

/** Body for `POST /dns/zones/{id}/records`. Call only for a valid form. */
export function toInput(f: DnsForm): S['DnsRecordInput'] {
  const type = f.type
  const value = type === 'CAA' ? `0 ${f.caaTag} "${f.caaValue.trim()}"`
    : type === 'TXT' ? stripTxtQuotes(f.value)
      : ['CNAME', 'NS', 'MX', 'SRV'].includes(type) ? normalizeHostname(f.value) : f.value.trim()
  return {
    name: f.name.trim().toLowerCase(),
    type,
    value,
    ttl: num(f.ttl),
    ...(type === 'MX' || type === 'SRV' ? { priority: num(f.priority) } : {}),
    ...(type === 'SRV' ? { weight: num(f.weight), port: num(f.port) } : {}),
    ...(['A', 'AAAA', 'CNAME'].includes(type) && f.proxied ? { proxied: true } : {}),
    comment: f.comment.trim() || null,
  }
}

/** Body for `PATCH …/records/{id}`: name and type cannot change (delete and add instead). */
export function toUpdate(f: DnsForm, acknowledgeProtected: boolean): S['DnsRecordUpdate'] {
  const { name: _n, type: _t, ...rest } = toInput(f)
  return { ...rest, acknowledgeProtected }
}

export function fromRecord(r: S['DnsRecord'], zoneDomain?: string): DnsForm {
  const f = emptyForm(r.type)
  // The API returns the full name; the form shows it relative to the zone (`@` = apex).
  let name = r.name
  if (zoneDomain) name = r.name === zoneDomain ? '@' : r.name.endsWith(`.${zoneDomain}`) ? r.name.slice(0, -zoneDomain.length - 1) : r.name
  f.name = name
  f.value = r.value
  f.ttl = r.ttl ? String(r.ttl) : ''
  f.priority = r.priority == null ? '' : String(r.priority)
  f.weight = r.weight == null ? '' : String(r.weight)
  f.port = r.port == null ? '' : String(r.port)
  f.proxied = !!r.proxied
  f.comment = r.comment ?? ''
  if (r.type === 'CAA') {
    const m = /^\d+\s+(issue|issuewild|iodef)\s+"?([^"]*)"?$/.exec(r.value.trim())
    if (m) { f.caaTag = m[1] as CaaTag; f.caaValue = m[2] }
  }
  return f
}

/** Display value of a record in tables (MX/SRV with their numbers in front). */
export function displayValue(r: S['DnsRecord']): string {
  if (r.type === 'MX' && r.priority != null) return `${r.priority} ${r.value}`
  if (r.type === 'SRV') return `${r.priority ?? 0} ${r.weight ?? 0} ${r.port ?? 0} ${r.value}`
  return r.value
}

/** Name relative to the zone for display (`@` for the apex). */
export function shortName(fullName: string, zoneDomain?: string): string {
  if (!zoneDomain) return fullName
  return fullName === zoneDomain ? '@' : fullName.endsWith(`.${zoneDomain}`) ? fullName.slice(0, -zoneDomain.length - 1) : fullName
}

/**
 * Guard for deleting records: protected records (mail, verification, certificate, ingress, system) need an explicit
 * acknowledgement before the *confirming* call; the dry run (plan) never carries it. Returns null when it must not be sent.
 */
export function deleteBody(record: Pick<S['DnsRecord'], 'protected'>, confirm: boolean, acknowledged: boolean): S['DnsRecordDeleteBody'] | null {
  if (!confirm) return { confirm: false, acknowledgeProtected: false }
  if (record.protected) return acknowledged ? { confirm: true, acknowledgeProtected: true } : null
  return { confirm: true, acknowledgeProtected: false }
}
