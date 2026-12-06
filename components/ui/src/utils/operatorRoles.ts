/** Logic of the role editor (Team & Rollen, ADR-0021): grouping and searching the capability catalog, selecting by area, never more than the editor holds. */

export interface Cap { id: string; area: string; action: string; sensitive: boolean; held: boolean }
export interface AreaGroup { area: string; label: string; caps: Array<Cap & { label: string }> }
export type CheckState = 'none' | 'some' | 'all'
export type Translate = (key: string, params?: Record<string, unknown>) => string

export const CONTENT_ACCESS = 'content.access'
/** Capabilities only the administrator holds: a fixed role can never contain them (server: `operator.role_admin_only`) */
export const ADMIN_ONLY = ['content.access', 'operator.team.manage', 'system.purge']

/** Plain-language label of one capability: "Dateien: ansehen"; `content.access` has its own sentence */
export function capLabel(cap: Pick<Cap, 'id' | 'area' | 'action'>, t: Translate): string {
  if (cap.id === CONTENT_ACCESS) return t('team.cap.content.access')
  return `${t(`team.area.${cap.area}`)}: ${t(`team.action.${cap.action}`)}`
}

const norm = (s: string) => s.toLocaleLowerCase().normalize('NFKD').replace(/\p{M}/gu, '')

/** Groups the catalog by area (sorted by the area label) and keeps only capabilities matching every word of the search (label, area, id) */
export function groupCatalog(items: Cap[], t: Translate, search = ''): AreaGroup[] {
  const words = norm(search).split(/\s+/).filter(Boolean)
  const groups = new Map<string, AreaGroup>()
  for (const cap of items) {
    const label = capLabel(cap, t)
    const haystack = norm(`${label} ${t(`team.area.${cap.area}`)} ${cap.id}`)
    if (!words.every((w) => haystack.includes(w))) continue
    const group = groups.get(cap.area) ?? { area: cap.area, label: t(`team.area.${cap.area}`), caps: [] }
    group.caps.push({ ...cap, label })
    groups.set(cap.area, group)
  }
  return [...groups.values()].sort((a, b) => a.label.localeCompare(b.label))
}

/** Checkbox state of an area header: only capabilities the editor holds count (the others can never be selected) */
export function areaState(selected: ReadonlySet<string>, group: Pick<AreaGroup, 'caps'>): CheckState {
  const selectable = group.caps.filter((c) => c.held)
  const on = selectable.filter((c) => selected.has(c.id)).length
  return on === 0 ? 'none' : on === selectable.length ? 'all' : 'some'
}

/** Selects or clears one capability; a capability the editor does not hold stays as it is */
export function toggleCap(selected: ReadonlySet<string>, cap: Pick<Cap, 'id' | 'held'>, on: boolean): Set<string> {
  const next = new Set(selected)
  if (!cap.held && on) return next
  if (on) next.add(cap.id)
  else next.delete(cap.id)
  return next
}

/** Selects or clears all capabilities of an area that the editor holds (visible ones only: a search narrows what is toggled) */
export function toggleArea(selected: ReadonlySet<string>, group: Pick<AreaGroup, 'caps'>, on: boolean): Set<string> {
  const next = new Set(selected)
  for (const cap of group.caps) {
    if (!cap.held) continue
    if (on) next.add(cap.id)
    else next.delete(cap.id)
  }
  return next
}

/** Selected capabilities the editor does not hold: the server would refuse them (`operator.role_escalation`) */
export function escalation(selected: ReadonlySet<string>, items: Cap[]): string[] {
  const held = new Map(items.map((c) => [c.id, c.held]))
  return [...selected].filter((id) => held.get(id) !== true)
}

/** What a save changes, for the confirmation text and the audit-minded eye */
export function roleDiff(before: readonly string[], after: ReadonlySet<string>): { added: string[]; removed: string[] } {
  const was = new Set(before)
  return { added: [...after].filter((c) => !was.has(c)).sort(), removed: before.filter((c) => !after.has(c)).sort() }
}

/** The role picker only offers roles whose capabilities the editor holds (`builtin: administrator` = everything) */
export function assignable(role: { id: string; capabilities: string[] }, items: Cap[]): boolean {
  const held = new Set(items.filter((c) => c.held).map((c) => c.id))
  return role.capabilities.every((c) => held.has(c))
}
