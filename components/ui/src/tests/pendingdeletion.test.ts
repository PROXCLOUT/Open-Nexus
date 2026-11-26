import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import PendingDeletionNote from '../components/domain/PendingDeletionNote.vue'
import { pendingDeletionRows } from '../utils/pendingDeletion'
import type { S } from '../api/types'

const usage = (pendingDeletion?: S['Usage']['pendingDeletion']): S['Usage'] => ({ services: 2, pendingDeletion })
const render = (u: S['Usage'] | undefined) => renderToString(createSSRApp({ render: () => h(PendingDeletionNote, { usage: u }) }).use(i18n))

describe('pendingDeletionRows', () => {
  it('lists only non-zero entries in a fixed order', () => {
    expect(pendingDeletionRows(usage({ services: 3, domains: 0, databases: 1, projects: 1 }))).toEqual([
      { key: 'projects', count: 1 }, { key: 'services', count: 3 }, { key: 'databases', count: 1 },
    ])
  })
  it('is empty without data or with all zero', () => {
    expect(pendingDeletionRows(undefined)).toEqual([])
    expect(pendingDeletionRows(usage())).toEqual([])
    expect(pendingDeletionRows(usage({ services: 0, domains: 0 }))).toEqual([])
  })
})

describe('PendingDeletionNote', () => {
  beforeAll(async () => { await setLocale('de') })
  it('renders nothing when nothing is in deletion', async () => {
    expect(await render(usage({ services: 0 }))).not.toContain('pending-deletion')
  })
  for (const [lang, title] of [['de', 'In Löschung – zählt nicht'], ['en', 'Being deleted – does not count'], ['fr', 'En suppression – ne compte pas'], ['es', 'En eliminación – no cuenta']] as const) {
    it(`shows the count, the title and the hint in ${lang}`, async () => {
      await setLocale(lang)
      const html = await render(usage({ services: 2, environments: 1 }))
      expect(html).toContain('pending-deletion')
      expect(html).toContain(title)
      expect(html).toMatch(/<strong class="tabular"[^>]*>2<\/strong>/)
      expect(html).toContain('class="hint"')
    })
  }
})
