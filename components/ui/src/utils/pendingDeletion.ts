import type { S } from '../api/types'

export type PendingKey = 'services' | 'domains' | 'databases' | 'temporaryAddresses' | 'projects' | 'environments'

const ORDER: PendingKey[] = ['projects', 'environments', 'services', 'domains', 'databases', 'temporaryAddresses']

/** Resources of environments and projects in their grace period (`usage.pendingDeletion`): they do not count against the plan limits. Only non-zero entries. */
export function pendingDeletionRows(usage: S['Usage'] | undefined): { key: PendingKey; count: number }[] {
  const p = usage?.pendingDeletion
  if (!p) return []
  return ORDER.map((key) => ({ key, count: p[key] ?? 0 })).filter((r) => r.count > 0)
}
