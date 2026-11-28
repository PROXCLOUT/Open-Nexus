import { describe, expect, it } from 'vitest'
import { documentRootPath, errorPageOk, formatHeaders, parseHeaders, parseIpList } from '../views/services/webSettings'
import { importAction, keyProblem, parseDotenv } from '../views/projects/envImport'

describe('document root preview', () => {
  it.each([['.', '/srv/project/www'], ['', '/srv/project/www'], ['public', '/srv/project/www/public'], ['a/b', '/srv/project/www/a/b']])('%j -> %s', (root, path) => expect(documentRootPath(root)).toBe(path))
})

describe('ip lists', () => {
  it('splits and deduplicates', () => expect(parseIpList('203.0.113.9\n10.0.0.0/8, 203.0.113.9')).toEqual({ ok: true, list: ['203.0.113.9', '10.0.0.0/8'] }))
  it('accepts IPv6', () => expect(parseIpList('2001:db8::1 2001:db8::/32')).toEqual({ ok: true, list: ['2001:db8::1', '2001:db8::/32'] }))
  it.each(['999.1.1.1', '10.0.0.0/40', 'abc', '1.2.3', '10.0.0.0/8/8'])('refuses %s', (bad) => expect(parseIpList(bad)).toEqual({ ok: false, bad }))
  it('empty is fine', () => expect(parseIpList('  \n')).toEqual({ ok: true, list: [] }))
})

describe('custom headers', () => {
  it('parses name: value lines', () => {
    const r = parseHeaders('X-Robots-Tag: noindex\n\nCache-Control: no-store')
    expect(r).toEqual({ ok: true, headers: { 'X-Robots-Tag': 'noindex', 'Cache-Control': 'no-store' } })
    expect(formatHeaders(r.ok ? r.headers : {})).toBe('X-Robots-Tag: noindex\nCache-Control: no-store')
  })
  it.each([
    ['no colon', 'format'], [': x', 'format'], ['Bad Name: x', 'name'], ['Host: x', 'name'], ['set-cookie: a=b', 'name'], ['X-Nexus-Debug: 1', 'name'],
    ['X-A: {env.SECRET}', 'value'], ['X-A: ' + 'a'.repeat(513), 'value'], ['X-A: ü', 'value'],
  ] as const)('refuses %j (%s)', (text, problem) => expect(parseHeaders(text)).toEqual({ ok: false, line: 1, problem }))
  it('allows at most 20', () => expect(parseHeaders(Array.from({ length: 21 }, (_, i) => `X-H${i}: 1`).join('\n'))).toEqual({ ok: false, line: 0, problem: 'count' }))
})

describe('error pages', () => {
  it.each([['', true], ['404.html', true], ['/errors/500.htm', true], ['x.txt', true], ['../x.html', false], ['a//b.html', false], ['shell.php', false], ['a b.html', false]])('%j -> %s', (p, ok) => expect(errorPageOk(p)).toBe(ok))
})

describe('.env import', () => {
  it('parses comments, export, quotes and inline comments', () => {
    const lines = parseDotenv('# comment\n\nexport APP_MODE=prod\nGREETING="hello\\nworld"\nRAW=\'a # b\'\nTOKEN=abc # trailing\nEMPTY=\n')
    expect(lines.map((l) => [l.key, l.value, l.problem])).toEqual([
      ['APP_MODE', 'prod', null], ['GREETING', 'hello\nworld', null], ['RAW', 'a # b', null], ['TOKEN', 'abc', null], ['EMPTY', '', null],
    ])
  })
  it('marks invalid, reserved and duplicate names', () => {
    const lines = parseDotenv('lower=1\nDB_HOST=x\nDATABASE_URL=y\nA=1\nA=2\nnot a pair')
    expect(lines.map((l) => l.problem)).toEqual(['invalid', 'reserved', 'reserved', null, 'duplicate', 'invalid'])
    expect(lines[4].line).toBe(5)
  })
  it('knows reserved names', () => {
    expect(keyProblem('PATH')).toBe('reserved')
    expect(keyProblem('NEXUS_X')).toBe('reserved')
    expect(keyProblem('_A')).toBe('invalid')
    expect(keyProblem('APP_KEY')).toBeNull()
  })
  it('previews what the import does', () => {
    const existing = [{ key: 'A', value: '1', secret: false }, { key: 'B', value: '1', secret: false }, { key: 'S', value: null, secret: true }]
    const act = (key: string, value: string) => importAction({ line: 1, key, value, problem: null }, existing)
    expect([act('A', '1'), act('B', '2'), act('C', '3'), act('S', 'x')]).toEqual(['same', 'changed', 'new', 'secret'])
  })
})
