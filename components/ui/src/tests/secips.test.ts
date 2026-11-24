import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import { banProblem, flag, formatDuration, isPrivate, jailName, overlaps, parseDuration, parseTarget, trustProblem } from '../components/security/ips/ipsFormat'

const SRC = join(__dirname, '..')
const IPS = join(SRC, 'components', 'security', 'ips')
const part = (l: string): Record<string, string> => JSON.parse(readFileSync(join(SRC, 'i18n', 'parts', `secips.${l}.json`), 'utf8'))

describe('duration input', () => {
  it('understands words in four languages and sums parts', () => {
    expect(parseDuration('10 Minuten')).toBe(600)
    expect(parseDuration('10 minutes')).toBe(600)
    expect(parseDuration('2h')).toBe(7200)
    expect(parseDuration('1 Tag')).toBe(86400)
    expect(parseDuration('2 heures')).toBe(7200)
    expect(parseDuration('3 días')).toBe(259200)
    expect(parseDuration('1h 30m')).toBe(5400)
    expect(parseDuration('1,5 Stunden')).toBe(5400)
    expect(parseDuration('90')).toBe(90)
  })
  it('rejects nonsense', () => {
    expect(parseDuration('')).toBeNull()
    expect(parseDuration('bald')).toBeNull()
    expect(parseDuration('10 Bananen')).toBeNull()
  })
  it('formats readable', async () => {
    await setLocale('de')
    expect(formatDuration(600)).toBe('10 Min.')
    expect(formatDuration(5400)).toBe('1 Std. 30 Min.')
    expect(formatDuration(14400)).toBe('4 Std.')
    expect(formatDuration(null)).toBe('–')
  })
})

describe('addresses', () => {
  it('parses IPv4, IPv6 and ranges', () => {
    expect(parseTarget('203.0.113.7')?.prefix).toBe(32)
    expect(parseTarget('203.0.113.0/24')?.prefix).toBe(24)
    expect(parseTarget('2001:db8::/48')?.family).toBe(6)
    expect(parseTarget('::1')?.prefix).toBe(128)
    expect(parseTarget('300.1.1.1')).toBeNull()
    expect(parseTarget('1.2.3.4/33')).toBeNull()
    expect(parseTarget('hello')).toBeNull()
  })
  it('detects overlap and private ranges', () => {
    expect(overlaps(parseTarget('10.0.0.0/8')!, parseTarget('10.2.3.4')!)).toBe(true)
    expect(overlaps(parseTarget('10.0.0.0/8')!, parseTarget('11.2.3.4')!)).toBe(false)
    expect(isPrivate(parseTarget('192.168.1.5')!)).toBe(true)
    expect(isPrivate(parseTarget('127.0.0.1')!)).toBe(true)
    expect(isPrivate(parseTarget('::1')!)).toBe(true)
    expect(isPrivate(parseTarget('fd00::1')!)).toBe(true)
    expect(isPrivate(parseTarget('203.0.113.7')!)).toBe(false)
  })
  it('blocks protected ban targets before the server does', () => {
    const allow = ['198.51.100.0/24']
    expect(banProblem('203.0.113.7', '203.0.113.7', allow)).toBe('own_ip')
    expect(banProblem('203.0.113.0/24', '203.0.113.7', allow)).toBe('own_ip')
    expect(banProblem('198.51.100.9', null, allow)).toBe('allowlisted')
    expect(banProblem('192.168.0.1', null, allow)).toBe('private')
    expect(banProblem('203.0.0.0/8', null, allow)).toBe('range_too_large')
    expect(banProblem('2001:db8::/32', null, allow)).toBe('range_too_large')
    expect(banProblem('x', null, allow)).toBe('invalid')
    expect(banProblem('203.0.113.9', '203.0.113.7', allow)).toBeNull()
    expect(banProblem('203.0.0.0/16', null, allow)).toBeNull()
  })
  it('limits and warns for trusted ranges', () => {
    expect(trustProblem('198.51.100.0/24')).toBeNull()
    expect(trustProblem('198.51.0.0/20')).toBe('wide')
    expect(trustProblem('198.0.0.0/8')).toBe('range_too_large')
    expect(trustProblem('2001:db8::/32')).toBe('wide')
    expect(trustProblem('2001::/16')).toBe('range_too_large')
  })
  it('makes flags from country codes', () => {
    expect(flag('DE')).toBe('🇩🇪')
    expect(flag('')).toBe('')
    expect(flag('Deutschland')).toBe('')
  })
})

describe('jail names', () => {
  beforeAll(async () => { await setLocale('de') })
  it('knows the seven standard jails and falls back to the raw text', () => {
    for (const id of ['sshd', 'sftp', 'panel-login', 'dovecot', 'postfix', 'wordpress-login', 'waf-repeat']) {
      expect(jailName(id, 'something.else')).not.toBe('something.else')
      expect(i18n.global.te(`secips.jail.${id}`)).toBe(true)
    }
    expect(jailName('crowdsecurity/ssh-bf', 'unknown.title')).toBe('unknown.title')
    expect(jailName('x', undefined)).toBe('x')
  })
})

describe('texts', () => {
  const de = part('de')
  it('all four languages have the same keys and parameters', () => {
    const params = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join()
    for (const l of ['en', 'fr', 'es']) {
      const o = part(l)
      expect(Object.keys(o).sort()).toEqual(Object.keys(de).sort())
      expect(Object.keys(de).filter((k) => params(de[k]) !== params(o[k]))).toEqual([])
    }
  })
  it('every key used in the area exists (static and enumerated dynamic ones)', () => {
    const all = new Set(Object.keys(JSON.parse(readFileSync(join(SRC, 'i18n', 'de.json'), 'utf8'))).concat(Object.keys(de)))
    const files = [...readdirSync(IPS).map((f) => join(IPS, f)), join(SRC, 'components', 'security', 'IpsPanel.vue')]
    const missing: string[] = []
    const dynamic: Record<string, string[]> = {
      'secips.sub.': ['overview', 'jails', 'bans', 'trusted', 'settings'],
      'secips.range.': ['24h', '7d', '30d'],
      'secips.bouncer.': ['edge', 'nftables'],
      'secips.origin_help.': ['local', 'community', 'manual', 'console'],
      'ips.origin.': ['local', 'community', 'manual', 'console'],
      'ips.engine.': ['crowdsec', 'fail2ban'],
      'ips.kind.': ['scenario', 'jail'],
      'secips.switch.lost_': ['crowdsec', 'fail2ban'],
      'secips.ban.problem_': ['invalid', 'range_too_large', 'own_ip', 'allowlisted', 'private'],
      'secips.allow.problem_': ['invalid', 'range_too_large', 'wide'],
      'secips.allow.source_': ['operator', 'control_plane', 'manual', 'trusted_from_ban'],
      'secips.jail.': ['sshd', 'sftp', 'panel-login', 'dovecot', 'postfix', 'wordpress-login', 'waf-repeat'],
      'secips.jail_help.': ['sshd', 'sftp', 'panel-login', 'dovecot', 'postfix', 'wordpress-login', 'waf-repeat'],
      'secips.unit.': ['s', 'min', 'h', 'd'],
      'secips.service.': ['web', 'login', 'ssh_gateway', 'mail', 'sftp', 'web_hint', 'login_hint', 'ssh_gateway_hint', 'mail_hint', 'sftp_hint'],
    }
    for (const f of files) {
      const src = readFileSync(f, 'utf8')
      for (const m of src.matchAll(/\bt\('([a-z0-9_.-]+)'/g)) if (!all.has(m[1])) missing.push(`${f}: ${m[1]}`)
      for (const m of src.matchAll(/\bt\(`([a-z0-9_.-]+)\$\{/g)) {
        const opts = dynamic[m[1]]
        if (!opts) missing.push(`${f}: unlisted dynamic ${m[1]}`)
        else for (const o of opts) if (!all.has(m[1] + o)) missing.push(`${f}: ${m[1]}${o}`)
      }
    }
    expect(missing).toEqual([])
  })
  it('server error codes of the area have a message', () => {
    for (const k of ['ips.use_switch_engine', 'ips.target_protected', 'ips.field_unsupported', 'ips.engine_unhealthy', 'ips_decision.not_found', 'ips_scenario.not_found', 'plan.ips_switch_engine', 'plan.ips_decisions_carried', 'plan.ips_features_lost', 'plan.ips_gap_seconds']) expect(de[k]).toBeTruthy()
  })
  it('form fields carry hint, help and example', () => {
    for (const base of ['secips.jails.maxretry', 'secips.jails.findtime', 'secips.jails.bantime', 'secips.ban.target', 'secips.ban.duration', 'secips.ban.reason', 'secips.trust.note', 'secips.trust.expires', 'secips.allow.cidr', 'secips.allow.note', 'secips.allow.expires', 'secips.set.ban_duration', 'secips.set.max_manual', 'secips.set.services', 'secips.set.community', 'secips.set.share', 'secips.set.console', 'secips.set.key', 'secips.set.retention', 'secips.set.spike', 'secips.set.spike_limit']) {
      for (const s of ['hint', 'help', 'example']) expect(de[`${base}_${s}`], `${base}_${s}`).toBeTruthy()
    }
  })
})
