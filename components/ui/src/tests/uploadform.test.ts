import { describe, expect, it } from 'vitest'
import { archiveNameValid, formatBytes, parseEnvLines, startCommandValid, uploadFormValid } from '@/views/services/uploadForm'

describe('upload form', () => {
  it('accepts zip and tar.gz names only', () => {
    expect(['a.zip', 'A.ZIP', 'x.tar.gz', 'x.tgz'].every(archiveNameValid)).toBe(true)
    expect(['a.rar', 'a.zip.exe', 'zip', 'a.tar'].some(archiveNameValid)).toBe(false)
  })
  it('lets the start command be empty and refuses shells and escapes', () => {
    expect(startCommandValid('')).toBe(true)
    expect(startCommandValid('node apps/server/dist/server.mjs')).toBe(true)
    expect(startCommandValid('npm start')).toBe(true)
    for (const bad of ['sh -c ls', 'node a.js; rm x', 'node ../x.js', 'node -e 1', 'node a.js | cat', 'bash x']) expect(startCommandValid(bad)).toBe(false)
  })
  it('parses env lines and refuses the variables of the platform', () => {
    expect(parseEnvLines('A=1\n\n# c\nB=x=y').items).toEqual([{ key: 'A', value: '1' }, { key: 'B', value: 'x=y' }])
    expect(parseEnvLines('A=1\nPORT=80').error).toEqual({ line: 2, reason: 'platform', key: 'PORT' })
    for (const k of ['PUBLIC_URL', 'TRUST_PROXY']) expect(parseEnvLines(`${k}=x`).error?.reason).toBe('platform')
    expect(parseEnvLines('novalue').error?.reason).toBe('shape')
    expect(parseEnvLines('1A=x').error?.reason).toBe('shape')
  })
  it('validates the whole form', () => {
    const f = { nodeVersion: '22' as const, startCommand: '', port: '3000', health: '/', env: '' }
    expect(uploadFormValid(f)).toBe(true)
    expect(uploadFormValid({ ...f, port: '0' })).toBe(false)
    expect(uploadFormValid({ ...f, env: 'TRUST_PROXY=0' })).toBe(false)
  })
  it('formats sizes', () => {
    expect(formatBytes(512)).toBe('512 B')
    expect(formatBytes(2 * 1024 * 1024)).toBe('2.0 MB')
  })
})
