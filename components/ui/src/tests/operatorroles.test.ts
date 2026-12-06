import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { areaState, assignable, capLabel, escalation, groupCatalog, roleDiff, toggleArea, toggleCap, type Cap } from '../utils/operatorRoles'

const dict: Record<string, string> = {
  'team.area.files': 'Dateien', 'team.area.billing': 'Abrechnung', 'team.area.content': 'Kundeninhalte',
  'team.action.read': 'ansehen', 'team.action.write': 'schreiben', 'team.action.manage': 'verwalten',
  'team.cap.content.access': 'Kundeninhalte ohne Support-Freigabe ansehen',
}
const t = (k: string) => dict[k] ?? k

const catalog: Cap[] = [
  { id: 'files.read', area: 'files', action: 'read', sensitive: false, held: true },
  { id: 'files.write', area: 'files', action: 'write', sensitive: false, held: true },
  { id: 'billing.manage', area: 'billing', action: 'manage', sensitive: false, held: false },
  { id: 'content.access', area: 'content', action: 'access', sensitive: true, held: true },
]

describe('operator role editor logic', () => {
  it('labels capabilities in plain language and gives content.access its own sentence', () => {
    expect(capLabel(catalog[0]!, t)).toBe('Dateien: ansehen')
    expect(capLabel(catalog[3]!, t)).toBe('Kundeninhalte ohne Support-Freigabe ansehen')
  })

  it('groups by area (sorted by label) and searches label, area and id, ignoring case and accents', () => {
    expect(groupCatalog(catalog, t).map((g) => g.area)).toEqual(['billing', 'files', 'content'].sort((a, b) => t(`team.area.${a}`).localeCompare(t(`team.area.${b}`))))
    expect(groupCatalog(catalog, t, 'DATEI').flatMap((g) => g.caps.map((c) => c.id))).toEqual(['files.read', 'files.write'])
    expect(groupCatalog(catalog, t, 'dateien schreiben').flatMap((g) => g.caps.map((c) => c.id))).toEqual(['files.write'])
    expect(groupCatalog(catalog, t, 'billing.manage')).toHaveLength(1)
    expect(groupCatalog(catalog, t, 'nichts davon')).toEqual([])
  })

  it('selects a whole area but only what the editor holds', () => {
    const groups = groupCatalog(catalog, t)
    const files = groups.find((g) => g.area === 'files')!
    const billing = groups.find((g) => g.area === 'billing')!
    let sel = toggleArea(new Set(), files, true)
    expect([...sel].sort()).toEqual(['files.read', 'files.write'])
    expect(areaState(sel, files)).toBe('all')
    sel = toggleCap(sel, catalog[1]!, false)
    expect(areaState(sel, files)).toBe('some')
    expect(areaState(toggleArea(new Set(), billing, true), billing)).toBe('none')
    expect(toggleCap(new Set(), catalog[2]!, true).size).toBe(0)
  })

  it('a search only toggles the visible capabilities of an area', () => {
    const narrowed = groupCatalog(catalog, t, 'schreiben').find((g) => g.area === 'files')!
    expect([...toggleArea(new Set(), narrowed, true)]).toEqual(['files.write'])
  })

  it('finds escalation: selected capabilities the editor does not hold or the catalog does not know', () => {
    expect(escalation(new Set(['files.read', 'billing.manage', 'unknown.cap']), catalog).sort()).toEqual(['billing.manage', 'unknown.cap'])
    expect(escalation(new Set(['files.read']), catalog)).toEqual([])
  })

  it('computes the diff of a save', () => {
    expect(roleDiff(['files.read', 'billing.read'], new Set(['files.read', 'files.write']))).toEqual({ added: ['files.write'], removed: ['billing.read'] })
  })

  it('offers only roles whose capabilities the editor holds', () => {
    expect(assignable({ id: 'a', capabilities: ['files.read'] }, catalog)).toBe(true)
    expect(assignable({ id: 'b', capabilities: ['files.read', 'billing.manage'] }, catalog)).toBe(false)
  })
})

describe('fixed roles (HP-10)', () => {
  const view = readFileSync(new URL('../views/settings/TeamRolesView.vue', import.meta.url), 'utf8')
  it('offers no way to create or delete a role; saving sends only the capabilities of a fixed role', () => {
    expect(view).not.toMatch(/api\.POST\('\/system\/operator-roles'/)
    expect(view).not.toMatch(/api\.DELETE\('\/system\/operator-roles/)
    expect(view).toMatch(/api\.PATCH\('\/system\/operator-roles\/\{roleId\}'[^\n]*body: \{ capabilities:/)
    expect(view).toMatch(/!r\.legacy/)
  })
})
