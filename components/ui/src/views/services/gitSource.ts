import type { components } from '@/api/schema'

type Service = components['schemas']['Service']
type Git = components['schemas']['GitSource']

/** The git source of a website or app service (ADR-0031: `private` marks a private GitHub repository), or null for every other service. */
export function gitSourceOf(service: Pick<Service, 'website' | 'app'> | null | undefined): Git | null {
  const source = (service?.app?.source ?? service?.website?.source) as { type?: string } | null | undefined
  return source && source.type === 'git' ? (source as Git) : null
}

/** Deploy-key URL forms the form accepts for a private repository: GitHub only, no credentials (the server normalises and enforces the same). */
export function looksLikeCredentialUrl(url: string): boolean {
  return /^[a-z][a-z0-9+.-]*:\/\/[^/@\s]+@/i.test(url) && !/^ssh:\/\/git@/i.test(url)
}
