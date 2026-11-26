import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { emptyRule, ruleFromApi, ruleToApi, scopesFor, splitHosts, unknownVariables, validateRule, RULE_SCOPES, SKIP_REASONS, TEMPLATE_KINDS, TEMPLATE_SCOPES, TUNNEL_STATES, TUNNEL_STATUSES, VARIABLES, ZONE_STATUSES, changeCount } from '../utils/dnsmanage'

const dir = join(__dirname, '..', 'i18n')
const load = (l: string): Record<string, string> => {
  const out: Record<string, string> = JSON.parse(readFileSync(join(dir, `${l}.json`), 'utf8'))
  for (const f of readdirSync(join(dir, 'parts')).filter((x) => x.endsWith(`.${l}.json`))) Object.assign(out, JSON.parse(readFileSync(join(dir, 'parts', f), 'utf8')))
  return out
}

describe('DNS-Vorlagen: Regeln wie auf dem Server prüfen', () => {
  it('MX, TXT, CAA, NS und SRV gelten nie für alle Subdomains', () => {
    for (const t of ['MX', 'TXT', 'CAA', 'NS', 'SRV'] as const) expect(scopesFor(t)).not.toContain('all_subdomains')
    for (const t of ['A', 'AAAA', 'CNAME'] as const) expect(scopesFor(t)).toEqual(RULE_SCOPES)
  })

  it('erkennt unbekannte Variablen und fehlende Pflichtfelder', () => {
    expect(unknownVariables('{{SERVER_IPV4}} {{ NOPE }}')).toEqual(['NOPE'])
    expect(validateRule({ ...emptyRule(), content: '{{SERVER_IPV4}}' })).toEqual({})
    expect(validateRule({ ...emptyRule(), content: '' }).content).toBe('content')
    expect(validateRule({ ...emptyRule(), content: '{{X}}' }).content).toBe('variable')
    expect(validateRule({ ...emptyRule(), type: 'MX', content: 'mail.example.org' }).priority).toBe('priority')
    expect(validateRule({ ...emptyRule(), type: 'MX', content: 'mail.example.org', priority: '10' })).toEqual({})
    expect(validateRule({ ...emptyRule(), type: 'TXT', content: 'v=spf1', scope: 'all_subdomains' }).scope).toBe('scope')
    expect(validateRule({ ...emptyRule(), content: '1.2.3.4', scope: 'selected_subdomains' }).hosts).toBe('hosts')
    expect(validateRule({ ...emptyRule(), type: 'NS', name: '@', content: 'ns.example.org' }).name).toBe('ns_apex')
  })

  it('wandelt Formular und API hin und zurück', () => {
    const form = { ...emptyRule(), type: 'CNAME' as const, name: 'WWW', content: '{{DOMAIN}}', proxied: true, scope: 'selected_subdomains' as const, hosts: 'Shop, blog;api' }
    const api = ruleToApi(form)
    expect(api).toMatchObject({ type: 'CNAME', name: 'www', proxied: true, scope: 'selected_subdomains', hosts: ['shop', 'blog', 'api'], ttl: null })
    expect(ruleFromApi(api).hosts).toBe('shop, blog, api')
    expect(ruleToApi({ ...emptyRule(), content: '1.2.3.4' }).hosts).toEqual([])
    expect(splitHosts(' a , b ')).toEqual(['a', 'b'])
  })

  it('zählt nur echte Änderungen einer Vorschau', () => {
    expect(changeCount(null)).toBe(0)
    expect(changeCount({ changes: [], summary: { create: 2, update: 1, delete: 0, skipped: 9 } })).toBe(3)
  })
})

describe('DNS-Verwaltung: Texte in allen Sprachen', () => {
  const families: Record<string, readonly string[]> = {
    'dns.template.kind': TEMPLATE_KINDS, 'dns.template.scope': TEMPLATE_SCOPES, 'dns.template.rule_scope': RULE_SCOPES, 'dns.template.mode': ['inherit', 'override'],
    'dns.template.action': ['create', 'update', 'delete', 'skipped'], 'dns.template.skip': SKIP_REASONS, 'dns.template.variable': VARIABLES, 'dns.provider.zone_status': ZONE_STATUSES,
    'dns.tunnel.status': TUNNEL_STATUSES, 'dns.tunnel.state': TUNNEL_STATES, 'dns.snapshot.reason': ['template_sync', 'import_replace', 'restore', 'manual'], 'dns.record.drift': ['missing', 'changed'],
  }
  for (const lang of ['de', 'en', 'fr', 'es']) {
    it(`${lang}: jeder Aufzählungswert und jedes Formularfeld hat seinen Text`, () => {
      const m = load(lang)
      const missing: string[] = []
      for (const [prefix, values] of Object.entries(families)) for (const v of values) if (!m[`${prefix}.${v}`]) missing.push(`${prefix}.${v}`)
      for (const r of SKIP_REASONS) if (!m[`dns.template.skip.${r}.simple`]) missing.push(`dns.template.skip.${r}.simple`)
      for (const f of ['dnsProvider.name', 'dnsProvider.apiToken', 'dnsProvider.accountId', 'dnsRecord.isLocked', 'dnsRecord.syncEnabled', 'dnsTemplate.name', 'dnsTemplate.scope', 'dnsTemplateRule.content', 'dnsTunnelHostname.hostname']) {
        for (const k of ['label', 'hint', 'help']) if (!m[`form.${f}.${k}`]) missing.push(`form.${f}.${k}`)
      }
      expect(missing).toEqual([])
    })
    it(`${lang}: alle Diagnose-Zustände des Hostings (Zertifikate, DNS, Mail, Tunnel, Pakete) haben Ursache und nächsten Schritt`, () => {
      const m = load(lang)
      const states = ['certificate.dns_not_pointing', 'certificate.rate_limited', 'certificate.caa_forbids', 'certificate.dns01_failed', 'certificate.expiring', 'certificate.expired', 'dns.delegation_mismatch', 'dns.dnssec_ds_missing', 'dns.sync_lag', 'dns.provider_auth_failed', 'dns.record_conflict',
        'mail.rdns_missing', 'mail.spf_invalid', 'mail.dkim_missing', 'mail.dmarc_missing', 'mail.incoming_unreachable', 'mail.port25_blocked', 'mail.server_offline', 'ingress.tunnel_down', 'ingress.token_invalid', 'package.integrity_mismatch', 'package.source_unreachable']
      expect(states.flatMap((s) => [`error_state.${s}.cause`, `error_state.${s}.next`]).filter((k) => !m[k])).toEqual([])
    })
  }
})
