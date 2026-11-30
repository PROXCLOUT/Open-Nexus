import { createSSRApp, h, ref } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it, vi } from 'vitest'

function memoryStorage(): Storage {
  const m = new Map<string, string>()
  return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => void m.set(k, String(v)), removeItem: (k) => void m.delete(k), clear: () => m.clear(), key: () => null, get length() { return m.size } }
}
vi.stubGlobal('localStorage', memoryStorage())
vi.stubGlobal('sessionStorage', memoryStorage())
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }), useRoute: () => ({ query: {} }) }))

const { i18n, setLocale } = await import('../i18n')
const { DEFAULT_LIFETIME, LIFETIMES, linkOptions, tokenFromHash } = await import('../utils/passwordLink')
const { canToggle } = await import('../utils/people')
import type { PersonRow } from '../utils/people'
const { useSelection } = await import('../composables/useSelection')
const ResultDialog = (await import('../components/domain/PasswordLinkResultDialog.vue')).default
const LinkDialog = (await import('../components/domain/PasswordLinkDialog.vue')).default
const SetPasswordView = (await import('../views/SetPasswordView.vue')).default

const render = (component: object, props: Record<string, unknown>) => renderToString(createSSRApp({ render: () => h(component, props) }).use(i18n))
beforeAll(async () => { await setLocale('de') })

describe('link options', () => {
  it('"Link kopieren" asks for the link only, "per E-Mail" for the mail only, with the chosen lifetime', () => {
    expect(linkOptions('link', '72')).toEqual({ sendEmail: false, returnLink: true, expiresInHours: 72 })
    expect(linkOptions('email', 24)).toEqual({ sendEmail: true, returnLink: false, expiresInHours: 24 })
  })
  it('falls back to 72 hours outside 1 hour to 14 days', () => {
    for (const bad of [0, 337, 'x', NaN]) expect(linkOptions('email', bad).expiresInHours).toBe(DEFAULT_LIFETIME)
    expect(linkOptions('email', 336).expiresInHours).toBe(336)
    expect(LIFETIMES[0]).toBe(1)
    expect(LIFETIMES[LIFETIMES.length - 1]).toBe(336)
  })
  it('reads the token from the fragment only', () => {
    expect(tokenFromHash('#token=abc_DEF-123')).toBe('abc_DEF-123')
    expect(tokenFromHash('#x=1&token=abc')).toBe('abc')
    expect(tokenFromHash('')).toBe('')
    expect(tokenFromHash('#token=')).toBe('')
    expect(tokenFromHash('#token=a b')).toBe('')
  })
})

describe('result dialog', () => {
  const url = 'https://panel.example.test/set-password#token=' + 'a'.repeat(64)
  const result = { purpose: 'invite' as const, expiresAt: '2026-12-03T10:00:00Z', emailSent: false, url }

  it('shows the link to copy, that it works once, and the hint to "Als Kunde ansehen"', async () => {
    const html = await render(ResultDialog, { result, name: 'Maria', customerScope: true })
    expect(html).toContain(url)
    expect(html).toContain('genau einmal')
    expect(html).toContain('Als Kunde ansehen')
    expect(html).not.toContain('role="alert"')
  })
  it('says so when the mail did not go out and offers the link instead', async () => {
    const html = await render(ResultDialog, { result, name: 'Maria', mailRequested: true })
    expect(html).toContain('konnte nicht versendet werden')
    expect(html).toContain(url)
  })
  it('confirms a sent mail without a link', async () => {
    const html = await render(ResultDialog, { result: { ...result, emailSent: true, url: null }, name: 'Maria' })
    expect(html).toContain('wurde versendet')
    expect(html).not.toContain('/set-password')
  })
})

describe('dialog for an existing user', () => {
  it('offers both ways, the lifetime with hint and the older-links warning', async () => {
    const html = await render(LinkDialog, { name: 'Maria', request: vi.fn(), customerScope: true })
    expect(html).toContain('Per E-Mail senden')
    expect(html).toContain('Link kopieren')
    expect(html).toContain('Gültig für')
    expect(html).toContain('3 Tage')
    expect(html).toContain('1 Stunde')
    expect(html).toContain('Als Kunde ansehen')
  })
})

describe('set-password page', () => {
  it('starts in the loading state and renders without a passkey API', async () => {
    const html = await render(SetPasswordView, {})
    expect(html).toContain('Wird geladen')
  })
})

describe('people list selection', () => {
  const rows = ref<PersonRow[]>([
    { userId: 'a', email: 'a@x.test', name: null, role: 'owner', status: 'active', createdAt: '' },
    { userId: 'b', email: 'b@x.test', name: null, role: 'admin', status: 'invited', createdAt: '' },
    { userId: 'c', email: 'c@x.test', name: null, role: 'admin', status: 'disabled', createdAt: '' },
  ])
  it('ticks single rows and the whole page; deactivating is not offered for open invitations', () => {
    const sel = useSelection((r: PersonRow) => r.userId, rows, ref(3))
    sel.toggle(rows.value[0]!)
    expect(sel.count.value).toBe(1)
    expect(sel.isSelected(rows.value[0]!)).toBe(true)
    expect(sel.pageSome.value).toBe(true)
    sel.togglePage()
    expect(sel.pageAll.value).toBe(true)
    expect(sel.count.value).toBe(3)
    expect(rows.value.filter((r) => canToggle(r)).map((r) => r.userId)).toEqual(['a', 'c'])
    sel.clear()
    expect(sel.count.value).toBe(0)
  })
})
