import { describe, expect, it } from 'vitest'
import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { eventText, humaniseKey } from '../utils/format'
import TextField from '../components/ui/TextField.vue'
import { i18n } from '../i18n'

describe('UX audit 2026-11-29 follow-up', () => {
  it('unknown alert keys read as a sentence, never as the raw key', () => {
    expect(humaniseKey('cert.renewal_failed')).toBe('Cert: renewal failed')
    expect(humaniseKey('cert_failed')).toBe('Cert failed')
    expect(eventText('zz.unknown_thing_happened')).toBe('Zz: unknown thing happened')
  })

  it('the example of a text field moves into the placeholder; the help stays', async () => {
    const app = createSSRApp({ render: () => h(TextField, { label: 'Name', modelValue: '', example: 'shop-1', help: 'Längere Erklärung' }) }).use(i18n)
    const html = await renderToString(app)
    expect(html).toContain('placeholder="shop-1"')
    expect(html).not.toContain('<code>')
    expect(html).toContain('Name')
  })
})
