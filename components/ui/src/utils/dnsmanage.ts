import type { S } from '@/api/types'

/**
 * DNS management (ADR-0025): helpers for the template editor, the preview of a template sync, drift and tunnels.
 * Validation mirrors the server (`TemplateRules::normalize`), which stays authoritative.
 */

export type RuleScope = S['DnsTemplateRuleScope']
export type TemplateRule = S['DnsTemplateRule']
export type TemplateChange = S['DnsTemplateChange']
export type DnsType = S['DnsRecordType']

export const TEMPLATE_KINDS = ['standard', 'wordpress', 'mail', 'static', 'tunnel', 'custom'] as const
export const TEMPLATE_SCOPES = ['global', 'customer', 'plan'] as const
export const RULE_SCOPES: RuleScope[] = ['apex', 'all_subdomains', 'selected_subdomains', 'specific_hostname']
export const VARIABLES = ['DOMAIN', 'HOSTNAME', 'ROOT_DOMAIN', 'SERVER_IPV4', 'SERVER_IPV6', 'MAIL_HOST', 'TUNNEL_TARGET'] as const
export const SKIP_REASONS = ['exists', 'manual_change', 'locked', 'excluded', 'conflict', 'protected', 'overridden', 'obsolete_kept'] as const
export const ZONE_STATUSES = ['pending', 'initializing', 'active', 'error', 'disabled'] as const
export const TUNNEL_STATES = ['ok', 'pending', 'missing', 'drift', 'error'] as const
export const TUNNEL_STATUSES = ['healthy', 'degraded', 'down', 'inactive', 'unknown'] as const

/** Types that may never apply to all subdomains blindly (MX, SPF/DKIM/DMARC/verification TXT, CAA, delegation, services) */
const EXPLICIT_ONLY: DnsType[] = ['MX', 'TXT', 'CAA', 'NS', 'SRV']

/** Scopes a type may have: the same rule as the server (`dns.template_scope_forbidden`) */
export function scopesFor(type: DnsType): RuleScope[] {
  return EXPLICIT_ONLY.includes(type) ? RULE_SCOPES.filter((s) => s !== 'all_subdomains') : RULE_SCOPES
}

export interface RuleForm {
  type: DnsType
  name: string
  content: string
  ttl: string
  priority: string
  weight: string
  port: string
  proxied: boolean
  comment: string
  scope: RuleScope
  hosts: string
}

export const emptyRule = (): RuleForm => ({ type: 'A', name: '@', content: '', ttl: '', priority: '', weight: '', port: '', proxied: false, comment: '', scope: 'apex', hosts: '' })

export function ruleFromApi(r: TemplateRule): RuleForm {
  const s = (v: number | null | undefined) => (v == null ? '' : String(v))
  return { type: r.type, name: r.name, content: r.content, ttl: s(r.ttl), priority: s(r.priority), weight: s(r.weight), port: s(r.port), proxied: r.proxied === true, comment: r.comment ?? '', scope: r.scope, hosts: (r.hosts ?? []).join(', ') }
}

const num = (v: string): number | null => (v.trim() === '' ? null : Number(v))

export function ruleToApi(f: RuleForm): TemplateRule {
  return {
    type: f.type,
    name: f.name.trim().toLowerCase(),
    content: f.content.trim(),
    scope: f.scope,
    ttl: num(f.ttl),
    ...(f.type === 'MX' || f.type === 'SRV' ? { priority: num(f.priority) } : {}),
    ...(f.type === 'SRV' ? { weight: num(f.weight), port: num(f.port) } : {}),
    ...(['A', 'AAAA', 'CNAME'].includes(f.type) && f.proxied ? { proxied: true } : {}),
    comment: f.comment.trim() || null,
    hosts: f.scope === 'selected_subdomains' || f.scope === 'specific_hostname' ? splitHosts(f.hosts) : [],
  }
}

export const splitHosts = (v: string): string[] => v.split(/[\s,;]+/).map((h) => h.trim().toLowerCase()).filter(Boolean)

export type RuleError = 'name' | 'content' | 'variable' | 'scope' | 'hosts' | 'priority' | 'weight' | 'port' | 'ttl' | 'ns_apex'

/** Field -> error code (text: `dnsx.rule.err.<code>`); an empty object means valid */
export function validateRule(f: RuleForm): Partial<Record<'name' | 'content' | 'scope' | 'hosts' | 'priority' | 'weight' | 'port' | 'ttl', RuleError>> {
  const e: ReturnType<typeof validateRule> = {}
  const name = f.name.trim().toLowerCase()
  if (!/^(@|\*|[a-z0-9_*]([a-z0-9_.*-]{0,251}[a-z0-9_])?)$/.test(name)) e.name = 'name'
  else if (f.type === 'NS' && name === '@') e.name = 'ns_apex'
  const content = f.content.trim()
  if (!content) e.content = 'content'
  else if (unknownVariables(`${content} ${name} ${f.comment}`).length) e.content = 'variable'
  if (!scopesFor(f.type).includes(f.scope)) e.scope = 'scope'
  if ((f.scope === 'selected_subdomains' || f.scope === 'specific_hostname') && splitHosts(f.hosts).length === 0) e.hosts = 'hosts'
  const int = (v: string, min: number, max: number) => /^\d+$/.test(v.trim()) && Number(v) >= min && Number(v) <= max
  if ((f.type === 'MX' || f.type === 'SRV') && !int(f.priority, 0, 65535)) e.priority = 'priority'
  if (f.type === 'SRV' && !int(f.weight, 0, 65535)) e.weight = 'weight'
  if (f.type === 'SRV' && !int(f.port, 1, 65535)) e.port = 'port'
  if (f.ttl.trim() && !int(f.ttl, 30, 86400)) e.ttl = 'ttl'
  return e
}

/** Variables `{{NAME}}` used in a text that the server does not know */
export function unknownVariables(text: string): string[] {
  return [...text.matchAll(/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/g)].map((m) => m[1]).filter((v) => !(VARIABLES as readonly string[]).includes(v))
}

/** The text of a variable placeholder, built here so that message files never contain braces */
export const placeholder = (name: string): string => `{{${name}}}`

export const actionTone = (a: TemplateChange['action']): 'ok' | 'info' | 'danger' | 'neutral' => (a === 'create' ? 'ok' : a === 'update' ? 'info' : a === 'delete' ? 'danger' : 'neutral')

export const zoneStatusTone = (s: string): 'ok' | 'info' | 'warn' | 'danger' | 'neutral' => (s === 'active' ? 'ok' : s === 'pending' || s === 'initializing' ? 'warn' : s === 'error' ? 'danger' : 'neutral')

export const tunnelTone = (s: string): 'ok' | 'info' | 'warn' | 'danger' | 'neutral' => (s === 'ok' || s === 'healthy' ? 'ok' : s === 'pending' ? 'info' : s === 'degraded' || s === 'missing' || s === 'drift' ? 'warn' : s === 'down' || s === 'error' ? 'danger' : 'neutral')

/** The origin of a record (`managedBy`) as a short badge tone */
export const originTone = (o: string): 'neutral' | 'info' | 'warn' => (o === 'template' ? 'info' : o === 'user' ? 'neutral' : 'warn')

/** Short text of a record value for tables */
export const clip = (v: string | null | undefined, n = 48): string => (!v ? '' : v.length > n ? `${v.slice(0, n - 1)}…` : v)

/** How many entries of a preview are real changes (create, update, delete) */
export const changeCount = (p: S['DnsTemplatePreview'] | null): number => (p ? p.summary.create + p.summary.update + p.summary.delete : 0)

/** The i18n key of a Cloudflare tunnel service shown to people ("Standard: Edge der Plattform") */
export const DEFAULT_SERVICE = 'http://127.0.0.1:18080'
