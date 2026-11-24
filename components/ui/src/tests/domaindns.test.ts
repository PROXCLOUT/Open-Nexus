import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import { hostnameProblem, isIdn, normalizeHostname, renameBody } from '../utils/hostname'
import { deleteBody, emptyForm, fromRecord, isIPv4, isIPv6, stripTxtQuotes, toInput, toUpdate, validateRecord, type DnsForm } from '../utils/dns'
import { usePlanConfirm } from '../composables/usePlanConfirm'
import PlanSteps from '../components/domain/PlanSteps.vue'
import DomainRenameDialog from '../components/domain/DomainRenameDialog.vue'
import PreviousHostnames from '../components/domain/PreviousHostnames.vue'
import DnsProtectedGuard from '../components/domain/DnsProtectedGuard.vue'
import type { Domain, Plan, S } from '../api/types'

async function render(component: Component, props: Record<string, unknown> = {}) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}
const form = (over: Partial<DnsForm>): DnsForm => ({ ...emptyForm(over.type ?? 'A'), name: 'www', ...over })

describe('Domain ändern: Anfrage und Plan', () => {
  beforeAll(async () => { await setLocale('de') })

  it('normalises the new hostname (case, scheme, trailing dot, IDN -> Punycode)', () => {
    expect(normalizeHostname('  HTTPS://Shop.Example.COM./pfad ')).toBe('shop.example.com')
    expect(normalizeHostname('bücher.de')).toBe('xn--bcher-kva.de')
    expect(isIdn('bücher.de')).toBe(true)
    expect(isIdn('example.com')).toBe(false)
  })

  it('validates the hostname and rejects the current one', () => {
    expect(hostnameProblem('', 'a.example.com')).toBe('empty')
    expect(hostnameProblem('shop', 'a.example.com')).toBe('single_label')
    expect(hostnameProblem('-a.example.com')).toBe('invalid')
    expect(hostnameProblem('a_b.example.com')).toBe('invalid')
    expect(hostnameProblem('example.123')).toBe('numeric_tld')
    expect(hostnameProblem(`${'a'.repeat(64)}.example.com`)).toBe('label_length')
    expect(hostnameProblem('a.example.com', 'a.example.com')).toBe('same')
    expect(hostnameProblem('neu.example.com', 'a.example.com')).toBeNull()
  })

  it('builds the rename payload: plan first (confirm false), redirect days clamped to 0..365', () => {
    expect(renameBody('neu.example.com', 30, false)).toEqual({ hostname: 'neu.example.com', redirectDays: 30, confirm: false })
    expect(renameBody('neu.example.com', 0, true)).toEqual({ hostname: 'neu.example.com', redirectDays: 0, confirm: true })
    expect(renameBody('x.example.com', 999, false).redirectDays).toBe(365)
    expect(renameBody('x.example.com', -5, false).redirectDays).toBe(0)
  })

  it('runs plan then job through PlanConfirm with that payload', async () => {
    const bodies: unknown[] = []
    const plan: Plan = { action: 'domain.rename', steps: [{ key: 'plan.domain_rename_certificate', params: { hostname: 'neu.example.com' } }] }
    const request = async (confirm: boolean) => {
      bodies.push(renameBody('neu.example.com', 30, confirm))
      return { data: confirm ? { id: 'J1', type: 'domain.route', status: 'queued', createdAt: 'x' } : plan, response: new Response(null, { status: confirm ? 202 : 200 }) }
    }
    const c = usePlanConfirm(request)
    await c.load()
    expect(c.plan.value).toEqual(plan)
    expect(bodies).toEqual([{ hostname: 'neu.example.com', redirectDays: 30, confirm: false }])
    await c.confirm()
    expect(bodies[1]).toEqual({ hostname: 'neu.example.com', redirectDays: 30, confirm: true })
    expect(c.jobId.value).toBe('J1')
  })

  it('a 501 from the not yet implemented API becomes the shared "Bald verfügbar" text', async () => {
    const c = usePlanConfirm(async () => ({ error: { status: 501, code: 'error.not_implemented', title: 'Not Implemented' }, response: new Response(null, { status: 501 }) }))
    await c.load()
    expect(c.plan.value).toBeUndefined()
    expect(c.error.value).toBe(i18n.global.t('soon.text'))
  })

  it('renders the plan steps in plain words (no raw keys)', async () => {
    const plan: Plan = {
      action: 'domain.rename',
      steps: [
        { key: 'plan.domain_rename_verify', params: { hostname: 'neu.example.com' } },
        { key: 'plan.domain_rename_certificate', params: { hostname: 'neu.example.com' } },
        { key: 'plan.domain_rename_route_switch', params: { hostname: 'neu.example.com' } },
        { key: 'plan.domain_rename_redirect', params: { hostname: 'alt.example.com', days: 30 } },
        { key: 'plan.domain_rename_old_route_remove', params: { hostname: 'alt.example.com' } },
      ],
    }
    const html = await render(PlanSteps, { plan })
    expect(html).toContain('Zertifikat')
    expect(html).toContain('neu.example.com')
    expect(html).toContain('30 Tage')
    expect(html).not.toContain('plan.domain_rename')
  })

  it('the dialog offers name field, 0-365 redirect slider with hint, help and example', async () => {
    const domain = { id: 'D1', hostname: 'alt.example.com', subscriptionId: 's', projectId: 'p', environmentId: 'e', serviceId: null, certificate: 'active', verification: { status: 'verified', txtName: null, txtValue: null, checkedAt: null }, dnsTarget: { type: 'A', value: '203.0.113.1' }, createdAt: 'x' } as Domain
    const html = await render(DomainRenameDialog, { domain })
    expect(html).toContain('type="range"')
    expect(html).toContain('min="0"')
    expect(html).toContain('max="365"')
    expect(html).toContain('Was ist das?')
    expect(html).toContain('Beispiel:')
    expect(html).toContain('alt.example.com')
  })

  it('lists former names with the redirect end date', async () => {
    const future = new Date(Date.now() + 10 * 86400_000).toISOString()
    const html = await render(PreviousHostnames, { items: [{ hostname: 'alt.example.com', redirectUntil: future }, { hostname: 'aelter.example.com', redirectUntil: null }] })
    expect(html).toContain('alt.example.com')
    expect(html).toContain('leitet weiter bis')
    expect(html).toContain('ohne Weiterleitung entfernt')
  })
})

describe('DNS-Eintrag: Formularprüfung je Typ', () => {
  it('A needs an IPv4 address, AAAA an IPv6 address', () => {
    expect(isIPv4('203.0.113.10')).toBe(true)
    expect(isIPv4('256.1.1.1')).toBe(false)
    expect(isIPv4('1.2.3')).toBe(false)
    expect(isIPv4('01.2.3.4')).toBe(false)
    expect(isIPv6('2001:db8::10')).toBe(true)
    expect(isIPv6('::1')).toBe(true)
    expect(isIPv6('2001:db8:::1')).toBe(false)
    expect(isIPv6('12345::1')).toBe(false)
    expect(isIPv6('203.0.113.10')).toBe(false)
    expect(validateRecord(form({ type: 'A', value: '203.0.113.10' }))).toEqual({})
    expect(validateRecord(form({ type: 'A', value: 'example.com' })).value).toBe('ipv4')
    expect(validateRecord(form({ type: 'AAAA', value: '203.0.113.10' })).value).toBe('ipv6')
    expect(validateRecord(form({ type: 'AAAA', value: '2001:db8::1' }))).toEqual({})
  })

  it('CNAME needs a host name and is not allowed on the apex', () => {
    expect(validateRecord(form({ type: 'CNAME', value: 'target.example.net' }))).toEqual({})
    expect(validateRecord(form({ type: 'CNAME', value: '203.0.113.10' })).value).toBe('host')
    expect(validateRecord(form({ type: 'CNAME', name: '@', value: 'target.example.net' })).name).toBe('cname_apex')
  })

  it('MX needs a host and a priority between 0 and 65535', () => {
    expect(validateRecord(form({ type: 'MX', name: '@', value: 'mail.example.com', priority: '10' }))).toEqual({})
    expect(validateRecord(form({ type: 'MX', name: '@', value: 'mail.example.com', priority: '' })).priority).toBe('priority')
    expect(validateRecord(form({ type: 'MX', name: '@', value: 'mail.example.com', priority: '70000' })).priority).toBe('priority')
    expect(validateRecord(form({ type: 'MX', name: '@', value: '1.2.3.4', priority: '10' })).value).toBe('host')
    expect(toInput(form({ type: 'MX', name: '@', value: 'Mail.Example.com.', priority: '10' }))).toMatchObject({ type: 'MX', value: 'mail.example.com', priority: 10 })
  })

  it('TXT strips pasted quotes and rejects empty text', () => {
    expect(stripTxtQuotes('"v=spf1 -all"')).toBe('v=spf1 -all')
    expect(stripTxtQuotes('"abc" "def"')).toBe('abcdef')
    expect(stripTxtQuotes('plain')).toBe('plain')
    expect(validateRecord(form({ type: 'TXT', name: '@', value: '""' })).value).toBe('txt_empty')
    expect(toInput(form({ type: 'TXT', name: '@', value: '"v=spf1 -all"' })).value).toBe('v=spf1 -all')
  })

  it('SRV needs _service._proto, priority, weight and port', () => {
    const ok = form({ type: 'SRV', name: '_sip._tcp', value: 'sip.example.com', priority: '10', weight: '5', port: '5060' })
    expect(validateRecord(ok)).toEqual({})
    expect(validateRecord({ ...ok, name: 'sip' }).name).toBe('srv_name')
    expect(validateRecord({ ...ok, port: '0' }).port).toBe('port')
    expect(validateRecord({ ...ok, weight: '' }).weight).toBe('weight')
    expect(toInput(ok)).toMatchObject({ priority: 10, weight: 5, port: 5060 })
  })

  it('CAA composes `0 tag "value"` and parses it back', () => {
    const f = form({ type: 'CAA', name: '@', caaTag: 'issue', caaValue: 'letsencrypt.org' })
    expect(validateRecord(f)).toEqual({})
    expect(toInput(f).value).toBe('0 issue "letsencrypt.org"')
    expect(validateRecord({ ...f, caaValue: 'a"b' }).caaValue).toBe('caa_value')
    const rec = { id: 'R', zoneId: 'Z', name: 'example.com', type: 'CAA', value: '0 issuewild "letsencrypt.org"', ttl: 300, managedBy: 'user', protected: false, state: 'applied' } as S['DnsRecord']
    expect(fromRecord(rec, 'example.com')).toMatchObject({ name: '@', caaTag: 'issuewild', caaValue: 'letsencrypt.org' })
  })

  it('validates names and TTL', () => {
    expect(validateRecord(form({ type: 'A', name: '', value: '1.2.3.4' })).name).toBe('name_empty')
    expect(validateRecord(form({ type: 'A', name: 'bad name', value: '1.2.3.4' })).name).toBe('name_invalid')
    expect(validateRecord(form({ type: 'A', name: '*.shop', value: '1.2.3.4' }))).toEqual({})
    expect(validateRecord(form({ type: 'A', value: '1.2.3.4', ttl: '10' })).ttl).toBe('ttl')
    expect(validateRecord(form({ type: 'A', value: '1.2.3.4', ttl: '3600' }))).toEqual({})
    expect(toInput(form({ type: 'A', value: '1.2.3.4' })).ttl).toBeNull()
  })

  it('an update never changes name or type', () => {
    const body = toUpdate(form({ type: 'A', value: '1.2.3.4' }), true)
    expect(body).not.toHaveProperty('name')
    expect(body).not.toHaveProperty('type')
    expect(body.acknowledgeProtected).toBe(true)
  })
})

describe('Geschützte DNS-Einträge: Löschschutz', () => {
  const prot = { protected: true } as S['DnsRecord']
  const free = { protected: false } as S['DnsRecord']

  it('the plan request (confirm false) never carries an acknowledgement', () => {
    expect(deleteBody(prot, false, true)).toEqual({ confirm: false, acknowledgeProtected: false })
  })

  it('a protected record cannot be confirmed without the explicit acknowledgement', () => {
    expect(deleteBody(prot, true, false)).toBeNull()
    expect(deleteBody(prot, true, true)).toEqual({ confirm: true, acknowledgeProtected: true })
  })

  it('an unprotected record needs none', () => {
    expect(deleteBody(free, true, false)).toEqual({ confirm: true, acknowledgeProtected: false })
  })

  it('PlanConfirm for a protected record never reaches the API without the tick', async () => {
    const calls: unknown[] = []
    const request = async (confirm: boolean) => {
      const body = deleteBody(prot, confirm, false)
      if (!body) throw new Error('blocked')
      calls.push(body)
      return { data: confirm ? { id: 'J', type: 'dns.record_change', status: 'queued', createdAt: 'x' } : { action: 'dns.record.delete', steps: [{ key: 'plan.dns_record_protected', params: { reason: 'mail', name: '@', type: 'MX' } }], destructive: true }, response: new Response(null, { status: confirm ? 202 : 200 }) }
    }
    const c = usePlanConfirm(request)
    await c.load()
    expect(c.plan.value?.destructive).toBe(true)
    await c.confirm()
    expect(calls).toEqual([{ confirm: false, acknowledgeProtected: false }])
    expect(c.jobId.value).toBe('')
    expect(c.error.value).not.toBe('')
  })

  it('the guard dialog names the consequence and offers no way on without ticking', async () => {
    await setLocale('de')
    const record = { id: 'R', zoneId: 'Z', name: 'example.com', type: 'MX', value: 'mail.example.com', ttl: 300, managedBy: 'mail', protected: true, protectedReason: 'mail', state: 'applied' } as S['DnsRecord']
    const html = await render(DnsProtectedGuard, { record, zoneDomain: 'example.com' })
    expect(html).toContain('E-Mail')
    expect(html).toContain('type="checkbox"')
    expect(html).toContain('Ich habe verstanden')
    const simple = await render(DnsProtectedGuard, { record, zoneDomain: 'example.com', simple: true })
    expect(simple).toContain('Nicht löschen.')
  })
})
