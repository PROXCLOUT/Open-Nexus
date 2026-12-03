import type { components } from '@/api/schema'

type Service = components['schemas']['Service']

/**
 * A service of a local store template whose source is a script runs no workload: no start/stop/restart, no resources
 * (the API answers 409 service.no_workload). A template of source `binary` (e.g. Lodestone) IS a workload (runtime `binary`)
 * and is controlled like an app (real host 2026-12-03: Lodestone could not be restarted).
 */
export function hasNoWorkload(service: Pick<Service, 'kind' | 'catalog' | 'runtime'> | null | undefined): boolean {
  return !!service && service.kind === 'catalog' && (service.catalog?.catalogId ?? '').startsWith('local.') && service.runtime?.kind !== 'binary'
}
