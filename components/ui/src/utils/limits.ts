import type { components } from '@/api/schema'

type Limits = components['schemas']['Limits']

/**
 * Every limit of a service plan, in display order. The `satisfies` check plus `_complete` make the build fail when
 * the contract adds a required limit that the forms don't know yet (that is how `maxProjects` once went missing).
 */
export const LIMIT_KEYS = [
  'cpu', 'memoryMB', 'diskGB', 'maxProjects', 'maxEnvironmentsPerProject', 'maxServices', 'maxDomains', 'maxDatabases',
  'backupRetentionDays', 'buildCpu', 'buildMemoryMB', 'buildDiskGB', 'buildTimeoutMinutes', 'maxTemporaryAddresses', 'maxCronJobs', 'maxPublicPorts',
] as const satisfies readonly (keyof Limits)[]

export type LimitKey = (typeof LIMIT_KEYS)[number]
const _complete: [Exclude<keyof Limits, LimitKey>] extends [never] ? true : never = true
void _complete

/** Sensible defaults for a new plan */
export const LIMIT_DEFAULTS: Record<LimitKey, number> = {
  cpu: 1, memoryMB: 1024, diskGB: 10, maxProjects: 3, maxEnvironmentsPerProject: 2, maxServices: 5, maxDomains: 5, maxDatabases: 2,
  backupRetentionDays: 14, buildCpu: 1, buildMemoryMB: 1024, buildDiskGB: 5, buildTimeoutMinutes: 15, maxTemporaryAddresses: 5, maxCronJobs: 10, maxPublicPorts: 0,
}
