import { describe, expect, it } from 'vitest'
import { binaryArgs, binaryEntryValid, binaryShaValid, binaryUrlValid, binaryValid, type BinaryForm } from '@/views/services/binaryForm'
import de from '@/i18n/parts/binaryapp.de.json'
import en from '@/i18n/parts/binaryapp.en.json'
import fr from '@/i18n/parts/binaryapp.fr.json'
import es from '@/i18n/parts/binaryapp.es.json'

const SUM = 'a'.repeat(64)
const ok = (): BinaryForm => ({ url: 'https://github.com/org/app/releases/download/v1/app', sha256: SUM, archive: 'none', entrypoint: '', args: '', tls: false, port: '8080', health: '/' })

describe('app form for a prebuilt program (runtime binary)', () => {
  it('accepts a plain https download with a checksum', () => {
    expect(binaryValid(ok())).toBe(true)
  })

  it('refuses everything that is not an https URL without credentials', () => {
    for (const url of ['http://h.example/a', 'file:///etc/passwd', 'https://u:p@h.example/a', '-o/etc/x', 'https://h.example/a b', 'https://h.example/a;b', 'ftp://h.example/a', '']) {
      expect(binaryUrlValid(url), url).toBe(false)
    }
  })

  it('requires a lower-case 64 digit checksum', () => {
    expect(binaryShaValid(SUM)).toBe(true)
    expect(binaryShaValid(' ' + SUM.toUpperCase() + ' ')).toBe(true) // trimmed and lower-cased when sent
    expect(binaryShaValid('')).toBe(false)
    expect(binaryShaValid('abc')).toBe(false)
    expect(binaryShaValid('g'.repeat(64))).toBe(false)
  })

  it('needs an entrypoint for archives and keeps it inside the archive', () => {
    expect(binaryEntryValid('none', '')).toBe(true)
    expect(binaryEntryValid('zip', '')).toBe(false)
    expect(binaryEntryValid('tar.gz', 'bin/app')).toBe(true)
    expect(binaryEntryValid('tar.gz', '../app')).toBe(false)
    expect(binaryEntryValid('tar.gz', '/bin/sh')).toBe(false)
    expect(binaryEntryValid('none', 'bin/app')).toBe(false)
  })

  it('takes one argument per line, no shell', () => {
    expect(binaryArgs('--a\n\n--b=1 2\r\n"quoted"')).toEqual(['--a', '--b=1 2', '"quoted"'])
    expect(binaryValid({ ...ok(), args: Array(65).fill('x').join('\n') })).toBe(false)
    expect(binaryValid({ ...ok(), args: 'x'.repeat(513) })).toBe(false)
  })

  it('needs a valid port', () => {
    expect(binaryValid({ ...ok(), port: '0' })).toBe(false)
    expect(binaryValid({ ...ok(), port: '70000' })).toBe(false)
    expect(binaryValid({ ...ok(), port: '16662' })).toBe(true)
  })

  it('has the same texts in de, en, fr and es', () => {
    const keys = Object.keys(de).sort()
    for (const other of [en, fr, es]) expect(Object.keys(other).sort()).toEqual(keys)
    expect(keys).toContain('services.wizard.kind_binary')
  })
})
