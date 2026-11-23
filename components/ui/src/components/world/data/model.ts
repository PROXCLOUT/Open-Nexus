import type { S } from '@/api/types'

export type ThreatMap = S['ThreatMap']
export type ThreatOrigin = S['ThreatOrigin']
export type ThreatTarget = S['ThreatTarget']
export type ThreatFlow = S['ThreatFlow']
export type LiveEvent = S['LiveEvent']
export type SecurityAnomaly = S['SecurityAnomaly']
export type SituationReport = S['SituationReport']
export type Kind = S['SecurityKind']
export type Range = '1h' | '24h' | '7d' | '30d'
export type ViewId = 'lage' | 'infra' | 'sicherheit' | 'kapazitaet' | 'gesundheit'

export const KINDS: Kind[] = ['waf', 'ips', 'login', 'bot', 'scan', 'malware']
export const RANGES: Range[] = ['1h', '24h', '7d', '30d']
export const VIEWS: ViewId[] = ['lage', 'infra', 'sicherheit', 'kapazitaet', 'gesundheit']

/** Where a widget's data comes from: the real endpoint, synthetic demo data, "not available yet" (501) or an error. */
export type Source = 'loading' | 'live' | 'demo' | 'pending' | 'error'

/** Filters shared by all views. */
export interface Filters {
  range: Range
  kinds: Kind[]
  /** Restrict to one server (topology id `server:<id>`) */
  serverId: string | null
  q: string
}

/** What the person selected; shared by all views (selecting a server/origin highlights it everywhere). */
export type Selection =
  | { type: 'server'; id: string }
  | { type: 'target'; id: string }
  | { type: 'origin'; id: string }
  | { type: 'event'; id: string }
  | null

/** Colors per kind: dark-mode steps of the categorical palette; always paired with an icon, a dash pattern and a label. */
export const KIND_COLOR: Record<Kind, string> = {
  waf: '#3987e5', ips: '#199e70', login: '#d95926', bot: '#d55181', scan: '#c98500', malware: '#9085e9',
}
/** Stroke dash per kind so lines differ without color. */
export const KIND_DASH: Record<Kind, string> = { waf: '', ips: '6 3', login: '2 3', bot: '10 3 2 3', scan: '1 4', malware: '8 4' }

/** Event type -> kind (vulnerability/cert events have no attack kind). */
export function kindOfEvent(type: LiveEvent['type']): Kind | 'cve' | 'cert' | null {
  if (type.startsWith('waf.')) return 'waf'
  if (type.startsWith('ips.')) return 'ips'
  if (type === 'login.failed_burst') return 'login'
  if (type === 'malware.found') return 'malware'
  if (type === 'vulnerability.new_critical') return 'cve'
  if (type === 'cert.expiring') return 'cert'
  return null
}

/** Maps a contract target (type + id) onto the topology node id. */
export function topoIdOf(type: string, id: string): string {
  return type === 'node' ? `server:${id}` : type === 'domain' ? `domain:${id}` : type === 'service' ? `service:${id}` : `${type}:${id}`
}

export type Vuln = S['Vulnerability']
export type NodeCapacity = S['NodeCapacity']
export type CapacityRow = { nodeId: string; name: string; capacity: NodeCapacity }
export type OriginDetail = S['ThreatOriginDetail']
export type IpDetail = S['SecurityIpDetail']

export interface HealthData {
  monitors: { id: string; name: string; status: 'up' | 'down' | 'degraded' | 'paused' | 'unknown'; uptime24h: number | null; lastCheckAt: string | null }[]
  certs: { id: string; host: string; notAfter: string | null; status: string }[]
  backups: { id: string; label: string; status: string; createdAt: string; restoreTestResult: 'passed' | 'failed' | null; restoreTestedAt: string | null }[]
  nodes: { id: string; name: string; status: string; healthy: boolean | null; uptimeSeconds: number | null }[]
}

/** The slice of the topology the generators need: servers and targets. */
export interface DemoTopo { servers: { id: string; label: string }[]; targets: { type: 'node' | 'domain' | 'service'; id: string; label: string; serverId: string }[] }
