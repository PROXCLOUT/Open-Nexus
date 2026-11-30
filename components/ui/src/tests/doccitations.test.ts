// @vitest-environment node
import { beforeAll, describe, expect, it } from 'vitest'
import { createSSRApp, defineComponent, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { i18n, setLocale } from '../i18n'
import { splitCitations } from '../composables/docCitations'
import EvidenceList from '../components/domain/EvidenceList.vue'

beforeAll(async () => { await setLocale('de') })

describe('doc citations in the answer', () => {
  it('turns [Title › Section](/docs/...) into links and keeps the rest as text', () => {
    const parts = splitCitations('Legen Sie ihn unter Sicherheit an [Sicherheit › Erneute Bestätigung](/docs/kunden/sicherheit#erneute-bestätigung). Mehr im [FAQ](/docs/faq).')
    expect(parts).toEqual([
      { text: 'Legen Sie ihn unter Sicherheit an ' },
      { label: 'Sicherheit › Erneute Bestätigung', href: '/docs/kunden/sicherheit#erneute-bestätigung' },
      { text: '. Mehr im ' },
      { label: 'FAQ', href: '/docs/faq' },
      { text: '.' },
    ])
  })
  it('never makes a link of anything but an internal /docs path', () => {
    for (const bad of ['[x](https://evil.example/docs/a)', '[x](javascript:alert(1))', '[x](//evil.example)', '[x](/api/v1/services)', '[x](/docsevil)']) {
      expect(splitCitations(bad)).toEqual([{ text: bad }])
    }
  })
  it('leaves plain text alone', () => {
    expect(splitCitations('Keine Quelle.')).toEqual([{ text: 'Keine Quelle.' }])
    expect(splitCitations('')).toEqual([{ text: '' }])
  })
})

describe('evidence list with documentation sources', () => {
  const RouterLink = defineComponent({ props: { to: { type: String, required: true } }, setup: (p, { slots }) => () => h('a', { href: p.to, class: 'rl' }, slots.default?.()) })
  const render = (items: unknown[]) => renderToString(createSSRApp({ render: () => h(EvidenceList, { items: items as never, label: 'Belege' }) }).use(i18n).component('RouterLink', RouterLink))

  it('shows a doc source as a link to the page section and a log line as text', async () => {
    const html = await render([
      { source: 'docs', text: 'Sicherheit › Passkey', link: '/docs/kunden/sicherheit#passkey' },
      { source: 'service:logs', time: null, text: 'FATAL: Out of memory' },
    ])
    expect(html).toContain('href="/docs/kunden/sicherheit#passkey"')
    expect(html).toContain('Sicherheit › Passkey')
    expect(html).toMatch(/<code class="tx"[^>]*>FATAL: Out of memory<\/code>/)
  })
  it('does not link a doc source whose link is not an internal docs path', async () => {
    const html = await render([{ source: 'docs', text: 'x', link: 'https://evil.example' }, { source: 'service:logs', text: 'y', link: '/docs/a' }])
    expect(html).not.toContain('href=')
  })
})
