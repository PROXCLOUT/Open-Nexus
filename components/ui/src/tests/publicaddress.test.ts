import { describe, expect, it } from 'vitest'
import { isHostname, isPublicIPv4, isPublicIPv6, validateAddress } from '@/utils/publicAddress'

describe('öffentliche Serveradresse', () => {
  it('akzeptiert öffentliche IPv4', () => {
    for (const ip of ['8.8.8.8', '93.184.216.34', '1.1.1.1', '172.32.0.1', '100.63.255.255']) expect(isPublicIPv4(ip), ip).toBe(true)
  })

  it('lehnt private und reservierte IPv4 ab', () => {
    for (const ip of ['10.0.0.1', '192.168.1.5', '172.16.0.1', '172.31.255.255', '127.0.0.1', '169.254.1.1', '100.64.0.9', '0.0.0.0', '192.0.2.1', '198.51.100.7', '203.0.113.7', '224.0.0.1', '255.255.255.255', '256.1.1.1', '1.2.3', 'abc', '01.2.3.4'])
      expect(isPublicIPv4(ip), ip).toBe(false)
  })

  it('akzeptiert globale IPv6 und lehnt andere ab', () => {
    expect(isPublicIPv6('2606:4700:4700::1111')).toBe(true)
    expect(isPublicIPv6('2a01:4f8:1:2::3')).toBe(true)
    for (const ip of ['::1', 'fe80::1', 'fd00::1', '2001:db8::1', '::', 'zz::1', '1:2:3', '2606:4700::1::2'])
      expect(isPublicIPv6(ip), ip).toBe(false)
  })

  it('prüft Hostnamen', () => {
    expect(isHostname('mail.pipercode.dev')).toBe(true)
    for (const h of ['localhost', 'mail_pipercode.dev', '-a.example.org', 'mail..example.org']) expect(isHostname(h), h).toBe(false)
  })

  it('meldet Fehler je Feld und erlaubt leere Werte', () => {
    expect(validateAddress({ publicIPv4: '', publicIPv6: '', publicHostname: '' })).toEqual({})
    expect(validateAddress({ publicIPv4: '8.8.8.8', publicIPv6: '', publicHostname: 'Mail.Example.org.' })).toEqual({})
    expect(validateAddress({ publicIPv4: '10.1.1.1', publicIPv6: 'fd00::1', publicHostname: 'x' })).toEqual({ publicIPv4: 'ipv4', publicIPv6: 'ipv6', publicHostname: 'hostname' })
  })
})
