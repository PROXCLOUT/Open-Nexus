import { describe, expect, it } from 'vitest'
import { defaultMode, exportFileName, importBody, MAX_BUNDLE_BYTES, normalizeId, parseBundle, suggestId } from '../components/store/storeBundle'

const good = { format: 'opennexus-store-item', formatVersion: 1, source: { id: 'local.demo', version: '1.0.0' }, item: { name: 'Demo' } }

describe('store bundle import logic', () => {
  it('accepts a valid bundle', () => {
    const r = parseBundle(JSON.stringify(good))
    expect(r.ok).toBe(true)
  })
  it('rejects invalid files with a reason', () => {
    expect(parseBundle('{nope')).toEqual({ ok: false, problem: 'invalid_json' })
    expect(parseBundle('[]')).toEqual({ ok: false, problem: 'invalid_json' })
    expect(parseBundle(JSON.stringify({ ...good, format: 'x' }))).toEqual({ ok: false, problem: 'wrong_format' })
    expect(parseBundle(JSON.stringify({ ...good, item: undefined }))).toEqual({ ok: false, problem: 'wrong_format' })
    expect(parseBundle(JSON.stringify({ ...good, formatVersion: 2 }))).toEqual({ ok: false, problem: 'wrong_version' })
    expect(parseBundle(JSON.stringify({ ...good, source: { id: 'kiwi', version: '1' } }))).toEqual({ ok: false, problem: 'bad_id' })
    expect(parseBundle('{}', MAX_BUNDLE_BYTES + 1)).toEqual({ ok: false, problem: 'too_large' })
  })
  it('normalizes and suggests ids in the local namespace', () => {
    expect(normalizeId('Mein Werkzeug!')).toBe('local.mein-werkzeug')
    expect(normalizeId('local.abc')).toBe('local.abc')
    expect(normalizeId('!')).toBe('')
    expect(suggestId('local.demo')).toBe('local.demo-kopie')
  })
  it('builds the import body and defaults the mode', () => {
    const b = parseBundle(JSON.stringify(good))
    if (!b.ok) throw new Error('bundle')
    expect(importBody(b.bundle, 'update', 'local.x')).toMatchObject({ mode: 'update' })
    expect(importBody(b.bundle, 'update', 'local.x')).not.toHaveProperty('newId')
    expect(importBody(b.bundle, 'new', 'local.x', true)).toMatchObject({ mode: 'new', newId: 'local.x', dryRun: true })
    expect(defaultMode(true)).toBe('update')
    expect(defaultMode(false)).toBe('new')
    expect(exportFileName('local.demo', '1.0.0')).toBe('local.demo-1.0.0.opennexus-store.json')
  })
})
