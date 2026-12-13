import { describe, expect, it } from 'vitest'
import { gitSourceOf, looksLikeCredentialUrl } from '@/views/services/gitSource'
import { ACCESS_KEYS, accessAllowed, accessDefault } from '@/utils/access'

describe('private git repositories (ADR-0031)', () => {
  it('refuses URLs with credentials, accepts the plain forms', () => {
    expect(looksLikeCredentialUrl('https://ghp_abc@github.com/o/r.git')).toBe(true)
    expect(looksLikeCredentialUrl('https://user:tok@github.com/o/r.git')).toBe(true)
    expect(looksLikeCredentialUrl('https://github.com/o/r')).toBe(false)
    expect(looksLikeCredentialUrl('ssh://git@github.com/o/r.git')).toBe(false)
    expect(looksLikeCredentialUrl('git@github.com:o/r.git')).toBe(false)
  })

  it('the switch is off by default and never assumed', () => {
    expect(ACCESS_KEYS).toContain('privateGit')
    expect(accessDefault('privateGit')).toBe(false)
    expect(accessAllowed({}, 'privateGit')).toBe(false)
    expect(accessAllowed({ privateGit: true }, 'privateGit')).toBe(true)
  })

  it('reads the git source of an app or a website, nothing else', () => {
    const app = { app: { source: { type: 'git', url: 'ssh://git@github.com/o/r.git', branch: 'main', private: true } } }
    expect(gitSourceOf(app as never)?.private).toBe(true)
    expect(gitSourceOf({ website: { source: { type: 'git', url: 'https://x/y', branch: 'main' } } } as never)?.private).toBeUndefined()
    expect(gitSourceOf({ app: { source: { type: 'image', image: 'x' } } } as never)).toBeNull()
    expect(gitSourceOf({} as never)).toBeNull()
  })
})
