import { describe, expect, it } from 'vitest'
import { childRoot, filesPathOf, normalizeDocumentRoot, parentRoot } from '../views/services/documentRoot'

describe('document root validation', () => {
  it.each([['', '.'], ['/', '.'], ['.', '.'], ['./', '.'], [' public ', 'public'], ['public/', 'public'], ['./web', 'web'], ['a/b/c', 'a/b/c'], ['sites/my-site_1/public.v2', 'sites/my-site_1/public.v2'], ['a/b/c/d/e/f/g/h/i/j', 'a/b/c/d/e/f/g/h/i/j']])(
    'normalizes %j to %j', (raw, value) => expect(normalizeDocumentRoot(raw)).toEqual({ ok: true, value }),
  )

  it.each([
    ['/public', 'absolute'], ['/etc/passwd', 'absolute'], ['../x', 'parent'], ['a/../b', 'parent'], ['a/b/c/d/e/f/g/h/i/j/k', 'depth'],
    ['a b', 'chars'], ['a\\b', 'chars'], ['a//b', 'chars'], ['a/./b', 'chars'], ['.git', 'chars'], ['a;b', 'chars'], ['{path}', 'chars'], ['~/x', 'chars'], ['ü', 'chars'],
  ] as const)('refuses %j (%s)', (raw, problem) => expect(normalizeDocumentRoot(raw)).toEqual({ ok: false, problem }))

  it('refuses very long values', () => expect(normalizeDocumentRoot('a'.repeat(256))).toEqual({ ok: false, problem: 'length' }))
  it('treats nullish as www', () => expect(normalizeDocumentRoot(undefined)).toEqual({ ok: true, value: '.' }))
})

describe('document root paths', () => {
  it('maps to the file manager path below www', () => {
    expect(filesPathOf('.')).toBe('/www')
    expect(filesPathOf('public')).toBe('/www/public')
    expect(filesPathOf('a/b')).toBe('/www/a/b')
  })
  it('walks up and down', () => {
    expect(childRoot('.', 'public')).toBe('public')
    expect(childRoot('a', 'b')).toBe('a/b')
    expect(parentRoot('a/b')).toBe('a')
    expect(parentRoot('a')).toBe('.')
    expect(parentRoot('.')).toBe('.')
  })
})
