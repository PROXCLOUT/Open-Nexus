import type { components } from '@/api/schema'

type Service = components['schemas']['Service']

/**
 * A service of a local store template whose source is a script runs no workload: no start/stop/restart, no resources
 * (the API answers 409 service.no_workload). A template of source `binary` (e.g. Lodestone) IS a workload (runtime `binary`)
 * and is controlled like an app (real host 2026-12-03: Lodestone could not be restarted).
 */
export function hasNoWorkload(service: Pick<Service, 'kind' | 'catalog' | 'runtime'> | null | undefined): boolean {
  return !!service && service.kind === 'catalog' && (service.catalog?.catalogId ?? '').startsWith('local.') && service.runtime?.kind !== 'binary' && !isImageService(service)
}

/** What the API shows of the container spec of an image service (ADR-0028); `CatalogSpec.image` is not in the contract yet (reported), so it is read defensively. */
export interface ImageView {
  image?: { name?: string; tag?: string; digest?: string; trust?: string }
  ports?: { name: string; proto: string; containerPort?: number; containerPortFrom?: number; containerPortTo?: number; public: boolean; publicPort?: number; upstream?: string }[]
  volumes?: { name: string; path: string; sizeGB: number }[]
  resources?: { memoryMB?: number; diskGB?: number; cpu?: number }
  network?: { egress?: string[] }
  tlsInsecureInternal?: boolean
}

export function imageOf(service: Pick<Service, 'catalog'> | null | undefined): ImageView | null {
  const spec = (service?.catalog as { image?: unknown } | null | undefined)?.image
  return spec && typeof spec === 'object' ? (spec as ImageView) : null
}

/** A container service from an image template: a workload (start, stop, logs, terminal into its instance), no script service. */
export function isImageService(service: Pick<Service, 'catalog'> | null | undefined): boolean {
  return imageOf(service) !== null
}
