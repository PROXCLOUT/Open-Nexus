import type { S } from '@/api/types'

/** Logic of the backup-target pages (ADR-0016, 1.2 #4): target types, FTP rules, schedules, retention sentence, snapshot paths. No UI, testable. */

export type TargetType = S['BackupTargetType']
export type FtpTls = 'explicit' | 'implicit'

export interface TargetTypeInfo {
  type: TargetType
  /** Lucide icon name (resolved in the component) */
  icon: 'Cloud' | 'Server' | 'Network' | 'HardDrive' | 'Database' | 'Repeat' | 'Boxes' | 'Folder'
  /** Fields shown in the form, in order */
  fields: string[]
  recommended?: boolean
  /** rclone or other "additional only" backends */
  additionalOnly?: boolean
}

/** Order = order in the picker. `sftp` is the recommended choice for "FTP-like" servers. */
export const TARGET_TYPES: TargetTypeInfo[] = [
  { type: 's3', icon: 'Cloud', fields: ['provider', 'endpoint', 'region', 'bucket', 'prefix', 'pathStyle'] },
  { type: 'b2', icon: 'Cloud', fields: ['bucket', 'prefix'] },
  { type: 'azure', icon: 'Cloud', fields: ['accountName', 'container', 'prefix'] },
  { type: 'gcs', icon: 'Cloud', fields: ['bucket', 'prefix'] },
  { type: 'swift', icon: 'Boxes', fields: ['endpoint', 'container', 'prefix'] },
  { type: 'sftp', icon: 'Network', fields: ['host', 'port', 'username', 'path', 'hostKeyFingerprint'], recommended: true },
  { type: 'ftp', icon: 'Server', fields: ['host', 'port', 'username', 'path', 'ftpTls'] },
  { type: 'rest', icon: 'Database', fields: ['endpoint', 'appendOnly'] },
  { type: 'rclone', icon: 'Repeat', fields: ['rcloneBackend'], additionalOnly: true },
  { type: 'node', icon: 'HardDrive', fields: ['nodeId', 'path'] },
  { type: 'local', icon: 'Folder', fields: ['path'] },
]

export const typeInfo = (type: string): TargetTypeInfo => TARGET_TYPES.find((x) => x.type === type) ?? TARGET_TYPES[0]

/** Credential fields per type (the `write` class; all values are secrets except noted). */
export const CREDENTIAL_FIELDS: Record<string, { key: string; secret: boolean; multiline?: boolean }[]> = {
  s3: [{ key: 'accessKeyId', secret: false }, { key: 'secretAccessKey', secret: true }],
  b2: [{ key: 'keyId', secret: false }, { key: 'applicationKey', secret: true }],
  azure: [{ key: 'accountKey', secret: true }],
  gcs: [{ key: 'serviceAccountJson', secret: true, multiline: true }],
  swift: [{ key: 'username', secret: false }, { key: 'password', secret: true }, { key: 'projectId', secret: false }],
  sftp: [{ key: 'privateKey', secret: true, multiline: true }, { key: 'passphrase', secret: true }],
  ftp: [{ key: 'password', secret: true }],
  rest: [{ key: 'username', secret: false }, { key: 'password', secret: true }],
  rclone: [{ key: 'remoteConfig', secret: true, multiline: true }],
  node: [],
  local: [],
}

/** Config fields that must be filled per type (the rest is optional). */
export const REQUIRED_CONFIG: Record<string, string[]> = {
  s3: ['endpoint', 'bucket'], b2: ['bucket'], azure: ['accountName', 'container'], gcs: ['bucket'], swift: ['endpoint', 'container'],
  sftp: ['host', 'username', 'hostKeyFingerprint'], ftp: ['host', 'username'], rest: ['endpoint'], rclone: [], node: ['nodeId'], local: ['path'],
}

/** Names of the missing required fields (config and credentials) for the form. */
export function missingFields(f: Pick<TargetForm, 'type' | 'name' | 'config' | 'credentials'>): string[] {
  const out: string[] = []
  if (f.name.trim().length < 2) out.push('name')
  for (const k of REQUIRED_CONFIG[f.type] ?? []) if (!f.config[k]) out.push(k)
  for (const c of CREDENTIAL_FIELDS[f.type] ?? []) if (!(f.type === 'sftp' && c.key === 'passphrase') && !f.credentials[c.key]) out.push(c.key)
  return out
}

/** Default port: FTP 21 (explicit TLS and plain), 990 (implicit), SFTP 22. */
export function defaultPort(type: string, tls: FtpTls = 'explicit'): number | null {
  if (type === 'sftp') return 22
  if (type === 'ftp') return tls === 'implicit' ? 990 : 21
  return null
}

export interface FtpState { acknowledgeDeleteRisk: boolean }

/** Why the FTP form cannot continue: FTP cannot enforce append-only, the operator must acknowledge that. Plain (unencrypted) FTP does not exist. */
export function ftpProblems(f: FtpState): 'delete_risk_unacknowledged'[] {
  return f.acknowledgeDeleteRisk ? [] : ['delete_risk_unacknowledged']
}

export interface TargetForm {
  type: TargetType
  name: string
  config: Record<string, string | number | boolean | null>
  credentials: Record<string, string>
  customerSelectable: boolean
  usage: 'primary' | 'additional'
  acknowledgeDeleteRisk: boolean
}

/** Body of `createBackupTarget`: only the fields of the type, empty strings dropped. FTP is always FTPS. */
export function buildTargetBody(f: TargetForm): S['BackupTargetInput'] {
  const info = typeInfo(f.type)
  const config: Record<string, unknown> = {}
  for (const k of info.fields) {
    const v = f.config[k]
    if (v !== undefined && v !== null && v !== '') config[k] = v
  }
  if (f.type === 'ftp') {
    config.ftpTls = f.config.ftpTls === 'implicit' ? 'implicit' : 'explicit'
  }
  const write = Object.fromEntries(Object.entries(f.credentials).filter(([, v]) => v !== ''))
  return {
    name: f.name.trim(),
    type: f.type,
    config,
    credentials: { write },
    customerSelectable: f.customerSelectable,
    usage: info.additionalOnly ? 'additional' : f.usage,
    ...(f.type === 'ftp' ? { acknowledgeDeleteRisk: f.acknowledgeDeleteRisk } : {}),
  } as S['BackupTargetInput']
}

/** The recovery key as a downloadable text (shown once). */
export function recoveryKeyFile(name: string, key: string, date = new Date()): { filename: string; content: string } {
  const slug = name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'ziel'
  return {
    filename: `notfallschluessel-${slug}.txt`,
    content: `OpenNexus OS - Notfallschlüssel (restic-Passphrase)\nZiel: ${name}\nErstellt: ${date.toISOString()}\n\n${key}\n\nBewahren Sie diese Datei getrennt vom Server auf. Ohne diesen Schlüssel sind die Sicherungen dieses Ziels nicht lesbar.\n`,
  }
}

// ── Schedules ─────────────────────────────────────────────────────────────────────────────────────

export type Frequency = 'hourly' | 'daily' | 'weekly' | 'monthly'
export interface ScheduleForm { frequency: Frequency; at: string; weekday: number; dayOfMonth: number }

/** Same conversion as the server: `frequency` + time -> cron. */
export function frequencyToCron(s: ScheduleForm): string {
  const [hh, mm] = s.at.split(':').map((x) => Number.parseInt(x, 10) || 0)
  switch (s.frequency) {
    case 'hourly': return `${mm} * * * *`
    case 'daily': return `${mm} ${hh} * * *`
    case 'weekly': return `${mm} ${hh} * * ${s.weekday}`
    default: return `${mm} ${hh} ${s.dayOfMonth} * *`
  }
}

/** Reads a cron back into the simple form when it has one of the four shapes; otherwise `null` (advanced). */
export function cronToFrequency(cron: string): ScheduleForm | null {
  const m = cron.trim().split(/\s+/)
  if (m.length !== 5 || !/^\d+$/.test(m[0])) return null
  const pad = (n: string) => n.padStart(2, '0')
  if (m[1] === '*' && m[2] === '*' && m[3] === '*' && m[4] === '*') return { frequency: 'hourly', at: `00:${pad(m[0])}`, weekday: 1, dayOfMonth: 1 }
  if (!/^\d+$/.test(m[1])) return null
  const at = `${pad(m[1])}:${pad(m[0])}`
  if (m[2] === '*' && m[3] === '*' && m[4] === '*') return { frequency: 'daily', at, weekday: 1, dayOfMonth: 1 }
  if (m[2] === '*' && m[3] === '*' && /^[0-6]$/.test(m[4])) return { frequency: 'weekly', at, weekday: Number(m[4]), dayOfMonth: 1 }
  if (/^\d+$/.test(m[2]) && m[3] === '*' && m[4] === '*') return { frequency: 'monthly', at, weekday: 1, dayOfMonth: Number(m[2]) }
  return null
}

const RANGES: [number, number][] = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 6]]

function field(expr: string, [lo, hi]: [number, number]): Set<number> | null {
  const out = new Set<number>()
  for (const part of expr.split(',')) {
    const m = /^(\*|\d+(?:-\d+)?)(?:\/(\d+))?$/.exec(part)
    if (!m) return null
    const step = m[2] ? Number(m[2]) : 1
    if (step < 1) return null
    let a = lo
    let b = hi
    if (m[1] !== '*') {
      const [x, y] = m[1].split('-').map(Number)
      a = x
      b = y ?? (m[2] ? hi : x)
    }
    if (a < lo || b > hi || a > b) return null
    for (let v = a; v <= b; v += step) out.add(v)
  }
  return out
}

/** Parses a 5-field cron (lists, ranges, steps); `null` when invalid. */
export function parseCron(cron: string): Set<number>[] | null {
  const parts = cron.trim().split(/\s+/)
  if (parts.length !== 5) return null
  const sets = parts.map((p, i) => field(p, RANGES[i]))
  return sets.every((s) => s !== null && s.size > 0) ? (sets as Set<number>[]) : null
}

/** The next `count` run times after `from` (local time of the browser; the preview is only an orientation). */
export function nextRuns(cron: string, from: Date, count = 8): Date[] {
  const f = parseCron(cron)
  if (!f) return []
  const [minutes, hours, days, months, weekdays] = f
  const domStar = cron.trim().split(/\s+/)[2] === '*'
  const dowStar = cron.trim().split(/\s+/)[4] === '*'
  const out: Date[] = []
  const day = new Date(from.getFullYear(), from.getMonth(), from.getDate())
  for (let i = 0; i < 800 && out.length < count; i++, day.setDate(day.getDate() + 1)) {
    if (!months.has(day.getMonth() + 1)) continue
    const domOk = days.has(day.getDate())
    const dowOk = weekdays.has(day.getDay())
    // Vixie cron: when both day fields are restricted, either one matches
    if (!(domStar || dowStar ? domOk && dowOk : domOk || dowOk)) continue
    for (const h of [...hours].sort((a, b) => a - b)) {
      for (const m of [...minutes].sort((a, b) => a - b)) {
        const t = new Date(day.getFullYear(), day.getMonth(), day.getDate(), h, m)
        if (t > from && out.length < count) out.push(t)
      }
    }
  }
  return out
}

// ── Retention ─────────────────────────────────────────────────────────────────────────────────────

export type RetentionUnit = 'hourly' | 'daily' | 'weekly' | 'monthly' | 'yearly'
export const RETENTION_UNITS: RetentionUnit[] = ['hourly', 'daily', 'weekly', 'monthly', 'yearly']

/** Non-zero parts of the sentence "Sie behalten: 24 stündliche, 7 tägliche, …" (the component picks singular or plural text per part). */
export function retentionParts(r: Partial<Record<RetentionUnit, number>>): { unit: RetentionUnit; count: number }[] {
  return RETENTION_UNITS.map((unit) => ({ unit, count: Number(r[unit] ?? 0) })).filter((p) => p.count > 0)
}

/** True when any unit is lower than before (needs `confirmRetentionReduction` and the preview). */
export function reducesRetention(before: Partial<Record<RetentionUnit, number>>, after: Partial<Record<RetentionUnit, number>>): boolean {
  return RETENTION_UNITS.some((u) => Number(after[u] ?? 0) < Number(before[u] ?? 0))
}

// ── Snapshot file browser ────────────────────────────────────────────────────────────────────────

export function joinPath(dir: string, name: string): string {
  return `${dir === '/' ? '' : dir.replace(/\/$/, '')}/${name}`
}
export function parentPath(path: string): string {
  const i = path.replace(/\/$/, '').lastIndexOf('/')
  return i <= 0 ? '/' : path.slice(0, i)
}
export function breadcrumbs(path: string): { label: string; path: string }[] {
  const out = [{ label: '/', path: '/' }]
  let cur = ''
  for (const seg of path.split('/').filter(Boolean)) {
    cur += `/${seg}`
    out.push({ label: seg, path: cur })
  }
  return out
}
/** A selected folder covers everything below it: drop paths that lie inside another selected path. */
export function minimalPaths(paths: string[]): string[] {
  const sorted = [...new Set(paths)].sort()
  return sorted.filter((p) => !sorted.some((q) => q !== p && p.startsWith(q.endsWith('/') ? q : `${q}/`)))
}

export type RestoreMode = S['RestoreMode']

/** Body of `restoreBackup` for the wizard. */
export function restoreBody(o: { mode: RestoreMode; confirm: boolean; newName?: string; paths?: string[]; overwrite?: boolean; serviceIds?: string[]; sourceTargetId?: string | null }): S['RestoreBackupRequest'] {
  return {
    confirm: o.confirm,
    mode: o.mode,
    ...(o.mode === 'new_environment' && o.newName ? { targetEnvironmentName: o.newName.trim() } : {}),
    ...(o.mode === 'files' ? { paths: minimalPaths(o.paths ?? []), overwrite: o.overwrite ?? false } : {}),
    ...(o.mode === 'databases' ? { serviceIds: o.serviceIds ?? [] } : {}),
    ...(o.sourceTargetId ? { sourceTargetId: o.sourceTargetId } : {}),
  } as S['RestoreBackupRequest']
}
