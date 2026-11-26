import type { S } from '@/api/types'

/** Numeric dotted-version comparison (`11.8` >= `10.11`); missing parts count as 0. */
export function versionAtLeast(actual: string | null | undefined, minimum: string | null | undefined): boolean {
  if (!minimum) return true
  const a = (actual ?? '0').split('.').map((n) => Number.parseInt(n, 10) || 0)
  const m = minimum.split('.').map((n) => Number.parseInt(n, 10) || 0)
  for (let i = 0; i < Math.max(a.length, m.length); i++) {
    const d = (a[i] ?? 0) - (m[i] ?? 0)
    if (d !== 0) return d > 0
  }
  return true
}

type Requirement = NonNullable<S['StoreItemStack']['requires']>[number]

/** Whether an existing database service can be offered for a stack requirement: same engine, online, version not below the minimum (the server checks again). */
export function databaseFits(service: S['Service'], req: Requirement): boolean {
  const db = service.database as { engine?: string; version?: string } | undefined
  return service.kind === 'database' && service.status === 'online' && db?.engine === req.engine && versionAtLeast(db.version, req.minVersion)
}
