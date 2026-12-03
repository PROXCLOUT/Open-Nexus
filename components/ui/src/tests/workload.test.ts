import { describe, expect, it } from 'vitest'
import { hasNoWorkload } from '@/views/services/workload'

// real host 2026-12-03: Lodestone (store template of source binary) could not be restarted, the panel hid the controls
describe('hasNoWorkload', () => {
  it('is true only for script templates of the local store', () => {
    expect(hasNoWorkload({ kind: 'catalog', catalog: { catalogId: 'local.kiwi' }, runtime: null } as never)).toBe(true)
    expect(hasNoWorkload({ kind: 'catalog', catalog: { catalogId: 'local.lodestone' }, runtime: { kind: 'binary' } } as never)).toBe(false)
    expect(hasNoWorkload({ kind: 'catalog', catalog: { catalogId: 'wordpress' }, runtime: { kind: 'container' } } as never)).toBe(false)
    expect(hasNoWorkload({ kind: 'app', runtime: { kind: 'node' } } as never)).toBe(false)
    expect(hasNoWorkload(null)).toBe(false)
  })
})
