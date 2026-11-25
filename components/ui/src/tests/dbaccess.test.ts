import { describe, expect, it } from 'vitest'
import { parseSources } from '../utils/dbaccess'
import { accessAllowed, accessDefault } from '../utils/access'

describe('external database access (ADR-0024)', () => {
  it('is off by default, for customers and for operators alike', () => {
    expect(accessDefault('externalDatabase')).toBe(false)
    expect(accessDefault('externalDatabaseAny')).toBe(false)
    expect(accessDefault('ssh')).toBe(true)
    expect(accessAllowed({}, 'externalDatabase')).toBe(false)
    expect(accessAllowed(undefined, 'externalDatabase', true)).toBe(false)
    expect(accessAllowed({ externalDatabase: true }, 'externalDatabase')).toBe(true)
    expect(accessAllowed({}, 'ssh')).toBe(true) // the other switches stay on when missing
  })

  it('accepts IPv4 addresses and CIDRs, one per line or separated, without duplicates', () => {
    expect(parseSources('203.0.113.7\n198.51.100.0/24, 203.0.113.7', 20, false)).toEqual({ sources: ['203.0.113.7', '198.51.100.0/24'], error: null })
  })

  it('refuses what the server refuses', () => {
    expect(parseSources('', 20, false).error).toBe('empty')
    expect(parseSources('2001:db8::1', 20, false).error).toBe('format')
    expect(parseSources('256.1.1.1', 20, false).error).toBe('format')
    expect(parseSources('10.0.0.0/33', 20, false).error).toBe('format')
    expect(parseSources('127.0.0.1', 20, false).error).toBe('range')
    expect(parseSources('224.0.0.1', 20, false).error).toBe('range')
    expect(parseSources('0.0.0.0/0', 20, false)).toMatchObject({ error: 'any', entry: '0.0.0.0/0' })
    expect(parseSources('0.0.0.0/0', 20, true).error).toBeNull()
    const many = Array.from({ length: 21 }, (_, i) => `203.0.113.${i + 1}`).join('\n')
    expect(parseSources(many, 20, false).error).toBe('too_many')
  })
})
