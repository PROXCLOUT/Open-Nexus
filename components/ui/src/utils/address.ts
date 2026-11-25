/** The address of a service (ADR-0019): own domain > temporary address > platform address (`*.nexus.localhost`, internal). */

export type AddressKind = 'custom' | 'temporary' | 'platform'
const RANK: Record<AddressKind, number> = { custom: 0, temporary: 1, platform: 2 }

export interface AddressLike { hostname: string; kind: AddressKind; verification?: { status?: string } }
export interface ServiceAddressLike { kind?: string; url?: string | null; urlKind?: AddressKind; internalUrl?: string | null }

/** Picks the primary of a list of domains (verified ones only; when none is verified, the first). Order inside a kind stays. */
export function pickPrimary<T extends AddressLike>(domains: readonly T[]): T | undefined {
  const verified = domains.filter((d) => d.kind !== 'custom' || !d.verification?.status || d.verification.status === 'verified')
  return [...(verified.length ? verified : domains)].sort((a, b) => RANK[a.kind] - RANK[b.kind])[0]
}

/** Only a real http(s) address is a link. */
export function safeHref(u?: string | null): string | undefined { return u && /^https?:\/\//.test(u) ? u : undefined }

/** What to show: the primary address and, for operators only, the internal platform address while a better one exists. */
export function serviceAddress(service: ServiceAddressLike, operator: boolean): { url?: string; kind: AddressKind; internal?: string } {
  return { url: safeHref(service.url), kind: service.urlKind ?? 'platform', internal: operator ? safeHref(service.internalUrl) : undefined }
}

/** Button "Temporäre Domain": web services only, for people who may manage domains; prominent while the service has nothing but the platform address. */
export function temporaryButton(service: ServiceAddressLike, canManage: boolean): { visible: boolean; prominent: boolean } {
  const visible = canManage && service.kind !== 'database'
  return { visible, prominent: visible && (service.urlKind ?? 'platform') === 'platform' }
}
