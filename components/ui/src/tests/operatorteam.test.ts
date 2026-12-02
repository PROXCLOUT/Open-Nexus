import { createSSRApp, h } from 'vue'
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
const { operatorGuard, planOperatorBulk } = await import('../utils/people')
import type { OperatorRow } from '../utils/people'
const Drawer = (await import('../components/domain/OperatorDrawer.vue')).default
const PersonDrawer = (await import('../components/domain/PersonDrawer.vue')).default

const render = (component: object, props: Record<string, unknown>) => renderToString(createSSRApp({ render: () => h(component, props) }).use(i18n))
beforeAll(async () => { await setLocale('de') })

const op = (id: string, role: string, status: OperatorRow['status'] = 'active'): OperatorRow & { name: string; email: string } => ({ id, role: { id: role }, status, name: id, email: `${id}.x` })

describe('operator protection', () => {
  it('protects oneself and the last active administrator, nobody else', () => {
    const all = [op('me', 'administrator'), op('boss', 'administrator'), op('tech', 'technician')]
    expect(operatorGuard(all[0]!, 'me', all)).toBe('self')
    expect(operatorGuard(all[1]!, 'me', all)).toBeNull()
    expect(operatorGuard(all[2]!, 'me', all)).toBeNull()
    const lone = [op('me', 'administrator'), op('boss', 'administrator', 'disabled'), op('tech', 'technician')]
    expect(operatorGuard(lone[1]!, 'me', lone)).toBeNull() // already off
    expect(operatorGuard(op('boss', 'administrator'), 'someone', [op('boss', 'administrator'), op('x', 'support')])).toBe('last_admin')
  })

  it('a bulk selection skips oneself and never takes the last administrator', () => {
    const all = [op('me', 'administrator'), op('a', 'administrator'), op('b', 'administrator'), op('t', 'technician'), op('i', 'support', 'invited')]
    const everyone = planOperatorBulk(all, all, 'me', 'remove')
    expect(everyone.run.map((o) => o.id)).toEqual(['a', 'b', 't', 'i'])
    expect(everyone.skipped.map((o) => o.id)).toEqual(['me'])
    const admins = [op('a', 'administrator'), op('b', 'administrator')]
    const others = planOperatorBulk(admins, [...admins, op('t', 'technician')], 'me', 'disabled')
    expect(others.run.map((o) => o.id)).toEqual(['a'])
    expect(others.skipped.map((o) => o.id)).toEqual(['b'])
    expect(planOperatorBulk([op('i', 'support', 'invited')], [op('i', 'support', 'invited')], 'me', 'disabled').skipped).toHaveLength(1)
  })
})

describe('operator drawer', () => {
  const row = { id: 'u1', email: 'tech.x', name: 'Tina Technik', status: 'active' as const, role: { id: 'technician', name: 'technician', builtin: true, grantsContentAccess: false } }
  const options = [{ value: 'technician', label: 'Techniker' }, { value: 'support', label: 'Support' }]

  it('shows status, role and the actions, with the help text', async () => {
    const html = await render(Drawer, { row, canManage: true, roleOptions: options, guard: null })
    expect(html).toContain('Tina Technik')
    expect(html).toContain('Aktiv')
    expect(html).toContain('Passwort-Link')
    expect(html).toContain('Deaktivieren')
    expect(html).toContain('Entfernen')
    expect(html).toContain('Deaktivieren sperrt den Zugang')
    expect(html).not.toContain('role="note"')
  })
  it('says why oneself or the last administrator cannot be deactivated or removed', async () => {
    const self = await render(Drawer, { row, canManage: true, roleOptions: options, guard: 'self' })
    expect(self).toContain('nicht selbst deaktivieren')
    expect(self).toContain('disabled')
    const last = await render(Drawer, { row, canManage: true, roleOptions: options, guard: 'last_admin' })
    expect(last).toContain('letzte aktive Administrator')
  })
  it('offers reactivation for a deactivated operator and no actions without the right', async () => {
    const off = await render(Drawer, { row: { ...row, status: 'disabled' as const }, canManage: true, roleOptions: options, guard: null })
    expect(off).toContain('>Wieder aktivieren<')
    expect(off).toContain('Deaktiviert')
    const readonly = await render(Drawer, { row, canManage: false, roleOptions: options, guard: null })
    expect(readonly).not.toContain('Passwort-Link')
  })
})

describe('subscription team drawer', () => {
  const person = { userId: 'u2', email: 'dev.x', name: 'Dana Dev', role: 'developer', status: 'active' as const, createdAt: '2026-12-01T10:00:00Z' }

  it('offers deactivating with the subscription wording, like the customer people', async () => {
    const html = await render(PersonDrawer, { scope: 'subscription', scopeId: 's1', row: person, canManage: true, roles: ['developer', 'editor', 'readonly'] })
    expect(html).toContain('Deaktivieren')
    expect(html).toContain('diesem Abonnement')
    expect(html).toContain('Passwort-Link')
  })
  it('offers reactivation for a deactivated member and no toggle for an open invitation', async () => {
    const off = await render(PersonDrawer, { scope: 'subscription', scopeId: 's1', row: { ...person, status: 'disabled' as const }, canManage: true, roles: ['developer'] })
    expect(off).toContain('>Wieder aktivieren<')
    const invited = await render(PersonDrawer, { scope: 'subscription', scopeId: 's1', row: { ...person, status: 'invited' as const }, canManage: true, roles: ['developer'] })
    expect(invited).not.toContain('>Wieder aktivieren<')
    expect(invited).not.toContain('>Deaktivieren<')
  })
})
