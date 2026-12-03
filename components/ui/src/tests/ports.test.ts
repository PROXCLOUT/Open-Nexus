import { describe, expect, it } from 'vitest'
import { readFileSync } from 'node:fs'
import { parsePortField, portAddress } from '../utils/ports'
import { LIMIT_DEFAULTS, LIMIT_KEYS } from '../utils/limits'

describe('public service ports', () => {
  it('accepts whole ports from 1 to 65535 and nothing else', () => {
    expect(parsePortField('25565', true)).toEqual({ value: 25565, error: null })
    expect(parsePortField(' 1 ', true)).toEqual({ value: 1, error: null })
    expect(parsePortField('65535', true)).toEqual({ value: 65535, error: null })
    for (const bad of ['0', '65536', '-1', '25565.5', '2e4', 'abc', '0x50', '123456']) expect(parsePortField(bad, true).error).toBe('format')
  })

  it('an empty public port means "next free", an empty target port is an error', () => {
    expect(parsePortField('', false)).toEqual({ value: null, error: null })
    expect(parsePortField('  ', true).error).toBe('format')
  })

  it('shows host:port, or only the number while the operator has set no public name', () => {
    expect(portAddress({ address: 'play.example.org:20000', publicPort: 20000 })).toBe('play.example.org:20000')
    expect(portAddress({ address: null, publicPort: 20000 })).toBe('20000')
  })

  it('maxPublicPorts is a known limit and off (0) by default', () => {
    expect(LIMIT_KEYS).toContain('maxPublicPorts')
    expect(LIMIT_DEFAULTS.maxPublicPorts).toBe(0)
  })

  it('every text of the panel exists in all four languages with the same parameters', () => {
    const load = (l: string) => JSON.parse(readFileSync(new URL(`../i18n/parts/ports.${l}.json`, import.meta.url), 'utf8')) as Record<string, string>
    const de = load('de')
    expect(Object.keys(de)).toEqual(expect.arrayContaining(['ports.title', 'ports.off', 'port.in_use', 'port.out_of_range', 'port.reserved']))
    const params = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',')
    for (const l of ['en', 'fr', 'es']) {
      const other = load(l)
      expect(Object.keys(other)).toEqual(Object.keys(de))
      for (const k of Object.keys(de)) expect(params(other[k]), `${l} ${k}`).toBe(params(de[k]))
    }
  })
})
