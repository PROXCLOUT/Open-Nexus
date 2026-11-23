import type { Me } from '@/api/types'

/**
 * Capabilities that drive navigation and visibility: the union of the platform-wide capabilities of `GET /me`
 * and the capabilities of every membership (customer/subscription scope). Individual actions still follow the
 * `permissions` of the resource.
 */
export function effectiveCapabilities(me: Pick<Me, 'capabilities' | 'memberships'> | null | undefined): string[] {
  if (!me) return []
  const out = new Set<string>(me.capabilities)
  for (const m of me.memberships ?? []) for (const c of m.capabilities ?? []) out.add(c)
  return [...out]
}

/** Roles that never need to see technical details by default. */
const CUSTOMER_ROLES = new Set(['owner', 'admin', 'editor', 'readonly'])

/**
 * "Einfache Ansicht" defaults to ON for people whose memberships are only customer/subscription roles
 * (owner, admin, editor, readonly). Operators and developers start with the technical view.
 */
export function simpleByDefault(me: Pick<Me, 'memberships'> | null | undefined): boolean {
  const ms = me?.memberships ?? []
  return ms.length > 0 && ms.every((m) => m.scope !== 'platform' && CUSTOMER_ROLES.has(m.role))
}
