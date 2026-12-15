import type { Component } from 'vue'
import {
  Package, Box, Boxes, Wrench, Terminal, ShieldCheck, Globe, Database, Mail, Cloud, Cog, Rocket, Bug, Bell, Gauge, FileText, Image, Lock,
  KeyRound, Network, HardDrive, Server, Workflow, Sparkles, Zap, Puzzle, BarChart3, Search as SearchIcon, Code2, GitBranch,
} from 'lucide-vue-next'
import type { S } from '@/api/types'

export type Detail = S['StoreItemAdminDetail']
export type VersionView = S['StoreItemVersion']
export type InputField = S['StoreItemInputField']
export type InputLink = S['InputHelpLink']
export const PHASES = ['install', 'update', 'uninstall', 'healthcheck'] as const
export type Phase = (typeof PHASES)[number]
export const CATEGORIES = ['cms', 'files', 'automation', 'monitoring', 'analytics', 'security', 'development', 'integration', 'other'] as const
export const INPUT_TYPES = ['text', 'password', 'number', 'bool', 'select'] as const
export const SOURCE_TYPES = ['script', 'compose', 'npm', 'apt', 'image'] as const
export type SourceType = (typeof SOURCE_TYPES)[number]
export const VISIBILITY = ['all', 'plans', 'operators'] as const
export const MAX_SCRIPT_KB = 64
export const NODE_VERSIONS = ['22', '24'] as const
/** Debian 13 packages a template may ask for: the fixed platform allowlist (the Chromium libraries of Playwright); the same table as nexusd and `StoreItemStack.systemPackages` */
export const SYSTEM_PACKAGES = [
  'fonts-liberation', 'fonts-noto-color-emoji', 'libasound2t64', 'libatk-bridge2.0-0t64', 'libatk1.0-0t64', 'libatspi2.0-0t64', 'libcairo2', 'libcups2t64',
  'libdrm2', 'libgbm1', 'libnspr4', 'libnss3', 'libpango-1.0-0', 'libxcomposite1', 'libxdamage1', 'libxfixes3', 'libxkbcommon0', 'libxrandr2',
] as const
export const PHP_VERSIONS = ['8.1', '8.2', '8.3', '8.4', '8.5'] as const
export const PHP_EXTENSIONS = ['bcmath', 'curl', 'gd', 'intl', 'mbstring', 'mysqli', 'opcache', 'pdo_mysql', 'pdo_pgsql', 'pgsql', 'redis', 'sodium', 'xml', 'zip', 'imagick', 'apcu'] as const
export const DB_ENGINES = ['mariadb', 'postgres'] as const
export const DB_FORMATS: Record<(typeof DB_ENGINES)[number], string> = {
  mariadb: 'mysql://{user}:{password}@{host}:{port}/{db}?serverVersion={version}-MariaDB&charset=utf8mb4',
  postgres: 'postgresql://{user}:{password}@{host}:{port}/{db}?serverVersion={version}&charset=utf8',
}
export const STACK_PLACEHOLDERS = ['user', 'password', 'host', 'port', 'db', 'version'] as const

/** Curated Lucide icons an operator can pick (names are the kebab-case names stored in `StoreItem.icon`). */
export const ICONS: Record<string, Component> = {
  package: Package, box: Box, boxes: Boxes, wrench: Wrench, terminal: Terminal, 'shield-check': ShieldCheck, globe: Globe, database: Database, mail: Mail, cloud: Cloud,
  cog: Cog, rocket: Rocket, bug: Bug, bell: Bell, gauge: Gauge, 'file-text': FileText, image: Image, lock: Lock, 'key-round': KeyRound, network: Network,
  'hard-drive': HardDrive, server: Server, workflow: Workflow, sparkles: Sparkles, zap: Zap, puzzle: Puzzle, 'bar-chart-3': BarChart3, search: SearchIcon, 'code-2': Code2, 'git-branch': GitBranch,
}

/** Free-form source fields of the editor; sent as `StoreItemSource` (the server validates the shape per type). */
export interface SourceDraft {
  type: SourceType
  gitUrl: string; gitRef: string; imageName: string; imageDigest: string
  composeDigest: string; composeImages: string
  package: string; version: string; integrity: string; registry: string
  snapshot: string; suite: string; sha256: string
  image: ImageDraft
}

export const IMAGE_TRUST = ['official', 'verified', 'community'] as const
export type ImageTrust = (typeof IMAGE_TRUST)[number]
export const DIGEST_RE = /^sha256:[0-9a-f]{64}$/
export interface ImagePortDraft { name: string; proto: 'tcp' | 'udp'; containerPort: string; public: boolean; publicPort: string; upstream: '' | 'http' | 'https' }
export interface ImageVolumeDraft { name: string; path: string; sizeGB: string }
export interface ImageEnvDraft { name: string; input: string; default: string }
/** The container source of a template (ADR-0028, `StoreItemSourceImage`) as the form edits it: numbers stay text until sent. */
export interface ImageDraft {
  name: string; tag: string; digest: string; trust: ImageTrust
  ports: ImagePortDraft[]; volumes: ImageVolumeDraft[]; env: ImageEnvDraft[]
  memoryMB: string; diskGB: string; cpu: string
  egress: string
  healthKind: 'none' | 'path' | 'tcp'; healthValue: string
  tlsInsecureInternal: boolean
}

export const emptyImage = (): ImageDraft => ({
  name: '', tag: 'latest', digest: '', trust: 'community', ports: [], volumes: [], env: [], memoryMB: '256', diskGB: '1', cpu: '0.5', egress: '', healthKind: 'none', healthValue: '', tlsInsecureInternal: false,
})
export const newImagePort = (): ImagePortDraft => ({ name: '', proto: 'tcp', containerPort: '', public: false, publicPort: '', upstream: '' })
export const newImageVolume = (): ImageVolumeDraft => ({ name: '', path: '', sizeGB: '1' })
export const newImageEnv = (): ImageEnvDraft => ({ name: '', input: '', default: '' })

/** Example template of contracts/entwurf-container-workloads.md: the digest stays empty on purpose, it is resolved (never guessed) before saving. */
export function examplePreset(): ImageDraft {
  return {
    name: 'registry.gitlab.com/example/app', tag: 'latest', digest: '', trust: 'community', tlsInsecureInternal: true,
    ports: [
      { name: 'panel', proto: 'tcp', containerPort: '8443', public: false, publicPort: '', upstream: 'https' },
      { name: 'game', proto: 'tcp', containerPort: '25565', public: true, publicPort: '25565', upstream: '' },
    ],
    volumes: [
      { name: 'servers', path: '/app/servers', sizeGB: '10' }, { name: 'backups', path: '/app/backups', sizeGB: '5' }, { name: 'logs', path: '/app/logs', sizeGB: '1' },
      { name: 'config', path: '/app/config', sizeGB: '1' }, { name: 'import', path: '/app/import', sizeGB: '3' },
    ],
    env: [{ name: 'TZ', input: 'TIMEZONE', default: 'Europe/Berlin' }],
    memoryMB: '4096', diskGB: '20', cpu: '2',
    egress: ['api.example.com:443', 'cdn.example.com:443', 'registry.example.com:443', 'updates.example.com:443'].join('\n'),
    healthKind: 'tcp', healthValue: '8443',
  }
}

/** The mounted data of the template in GB: counts against the quota of every customer who installs it. */
export const imageDiskTotal = (d: ImageDraft): number => (Number(d.diskGB) || 0) + d.volumes.reduce((n, v) => n + (Number(v.sizeGB) || 0), 0)

/** What is obviously wrong with an image draft (i18n key suffixes under `storeadmin.image.problem.`); client-side mirror of the server rules, the server decides. */
export function imageProblems(d: ImageDraft): string[] {
  const out: string[] = []
  if (!/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?(\/[a-z0-9]([a-z0-9._-]*[a-z0-9])?)+$/.test(d.name.trim())) out.push('name')
  if (!DIGEST_RE.test(d.digest.trim())) out.push('digest')
  if (d.volumes.some((v) => !v.name.trim() || !/^\/[^\s]*[^/\s]$/.test(v.path) || v.path.split('/').includes('..') || v.path.includes('//') || !(Number(v.sizeGB) >= 1))) out.push('volume')
  if (d.ports.some((p) => !p.name.trim() || !(Number(p.containerPort) >= 1 && Number(p.containerPort) <= 65535))) out.push('port')
  if (d.ports.filter((p) => p.upstream !== '').length > 1) out.push('upstream')
  if (d.tlsInsecureInternal && !d.ports.some((p) => p.upstream === 'https')) out.push('tls')
  if (!(Number(d.memoryMB) >= 64) || !(Number(d.cpu) >= 0.1) || !(Number(d.diskGB) >= 1)) out.push('resources')
  if (d.egress.split('\n').map((l) => l.trim()).filter(Boolean).some((e) => egressProblem(e) !== null || e.startsWith('*') || /:\d+-\d+$/.test(e))) out.push('egress')
  return out
}

export const PRICE_INTERVALS = ['once', 'monthly', 'yearly'] as const

/** Price and entitlements as the form edits them (`StoreItemPricing`): the amount is text in the currency's main unit. */
export interface PricingDraft {
  type: 'free' | 'paid'
  amount: string; currency: string; interval: (typeof PRICE_INTERVALS)[number]; providerPriceId: string
  everyone: boolean; planIds: string[]; customerIds: string[]; subscriptionIds: string[]
}

/** "19,00" or "19.00" to minor units (1900); null when it is not a positive amount with at most two decimals. */
export function parseAmount(text: string): number | null {
  const m = /^\s*(\d{1,6})(?:[.,](\d{1,2}))?\s*$/.exec(text)
  if (!m) return null
  const minor = Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0') || 0)
  return minor > 0 ? minor : null
}

export const amountText = (minor: number | null | undefined): string => (minor == null ? '' : (minor / 100).toFixed(2))

export function pricingDraft(p: S['StoreItemPricing'] | undefined): PricingDraft {
  const f = p?.freeFor
  return {
    type: p?.type ?? 'free', amount: amountText(p?.price?.amount), currency: p?.price?.currency ?? 'eur', interval: p?.price?.interval ?? 'monthly', providerPriceId: p?.providerPriceId ?? '',
    everyone: f?.everyone ?? false, planIds: [...(f?.planIds ?? [])], customerIds: [...(f?.customerIds ?? [])], subscriptionIds: [...(f?.subscriptionIds ?? [])],
  }
}

/** The API shape; null when a paid entry has no valid amount yet. */
export function pricingBody(d: PricingDraft): S['StoreItemPricing'] | null {
  if (d.type === 'free') return { type: 'free' }
  const amount = parseAmount(d.amount)
  if (amount === null || !/^[a-z]{3}$/.test(d.currency)) return null
  return {
    type: 'paid', price: { amount, currency: d.currency, interval: d.interval }, providerPriceId: d.providerPriceId.trim() || null,
    freeFor: { everyone: d.everyone, planIds: d.planIds, customerIds: d.customerIds, subscriptionIds: d.subscriptionIds },
  }
}

/**
 * The stack of a template (ADR-0018, addendum "Stack") as the form edits it: the website and one database that the installation creates and links.
 * `enabled: false` is no stack (`stack: null`).
 */
export interface StackDraft {
  enabled: boolean
  website: boolean; documentRoot: string; phpVersion: string; extensions: string[]; node: string; urlAs: string
  /** A Node.js service instead of the PHP website (the two exclude each other): the install script builds its code, the platform starts it */
  app: boolean; appNode: string; appStart: string; appPort: string; appHealth: string; appUrlAs: string
  systemPackages: string[]
  database: boolean; engine: (typeof DB_ENGINES)[number]; minVersion: string; version: string; as: string; format: string
}

export const emptyStack = (): StackDraft => ({
  enabled: false, website: true, documentRoot: 'public', phpVersion: '8.4', extensions: [], node: '', urlAs: '',
  app: false, appNode: '22', appStart: '', appPort: '', appHealth: '/', appUrlAs: '', systemPackages: [],
  database: true, engine: 'mariadb', minVersion: '', version: '', as: 'DATABASE_URL', format: DB_FORMATS.mariadb,
})

export function stackDraft(st: S['StoreItemStack'] | null | undefined): StackDraft {
  const d = emptyStack()
  if (!st) return d
  const web = st.website
  const db = st.requires?.[0]
  const app = st.app
  return {
    enabled: true,
    app: !!app, appNode: app?.node ?? '22', appStart: app?.startCommand ?? '', appPort: app?.port === undefined ? '' : String(app.port), appHealth: app?.healthPath ?? '/', appUrlAs: app?.urlAs ?? '',
    systemPackages: [...(st.systemPackages ?? [])],
    website: !!web, documentRoot: web?.documentRoot ?? 'public', phpVersion: web?.php?.version ?? '8.4', extensions: [...(web?.php?.extensions ?? [])], node: web?.node ?? '', urlAs: web?.urlAs ?? '',
    database: !!db, engine: db?.engine ?? 'mariadb', minVersion: db?.minVersion ?? '', version: db?.version ?? '', as: db?.as ?? 'DATABASE_URL', format: db?.format ?? DB_FORMATS[db?.engine ?? 'mariadb'],
  }
}

/** The API shape; `null` removes the stack. */
export function stackBody(d: StackDraft): S['StoreItemStack'] | null {
  if (!d.enabled) return null
  const app = d.app ? {
    app: { node: d.appNode as '22' | '24', startCommand: d.appStart.trim(), ...(d.appPort.trim() ? { port: Number(d.appPort) } : {}), healthPath: d.appHealth.trim() || '/', urlAs: d.appUrlAs.trim() || null },
  } : {}
  const packages = d.systemPackages.length > 0 ? { systemPackages: SYSTEM_PACKAGES.filter((p) => d.systemPackages.includes(p)) } : {}
  return {
    ...app, ...packages,
    website: d.website && !d.app ? { documentRoot: d.documentRoot.trim() || '.', php: { version: d.phpVersion, extensions: [...d.extensions] }, ...(d.node ? { node: d.node as '22' | '24' } : {}), urlAs: d.urlAs.trim() || null } : null,
    requires: d.database ? [{ kind: 'database', engine: d.engine, minVersion: d.minVersion.trim() || null, version: d.version.trim() || null, as: d.as.trim(), format: d.format.trim() }] : [],
  }
}

/** What is wrong with a stack draft (i18n key suffixes under `storeadmin.stack.problem.`), client-side mirror of the server rules; the server decides. */
export function stackProblems(d: StackDraft, inputKeys: string[]): string[] {
  if (!d.enabled) return []
  const out: string[] = []
  if (!d.website && !d.database && !d.app) out.push('empty')
  if (d.app) {
    const words = d.appStart.trim().split(/ +/).filter(Boolean)
    const sh = words[0] === 'sh'
    const ok = sh ? words.length === 2 && /^\/srv\/project\/[A-Za-z0-9._/-]{1,200}\.sh$/.test(words[1]) && !words[1].includes('..') && !words[1].includes('//') : ['node', 'npm', 'npx'].includes(words[0] ?? '') && words.every((w) => /^[A-Za-z0-9._:/@=,+-]{1,200}$/.test(w))
    if (!ok || d.appStart.length > 200) out.push('app_start')
    if (d.appPort.trim() !== '' && !(Number.isInteger(Number(d.appPort)) && Number(d.appPort) >= 1024 && Number(d.appPort) <= 65535)) out.push('app_port')
    if (!/^\/[A-Za-z0-9._~/%=+:@,?-]{0,199}$/.test(d.appHealth.trim() || '/')) out.push('app_health')
    if (d.appUrlAs.trim() !== '' && !/^[A-Z][A-Z0-9_]{0,63}$/.test(d.appUrlAs.trim())) out.push('url_as')
  }
  if (d.website && !/^(\.|[A-Za-z0-9][A-Za-z0-9._-]{0,63}(\/[A-Za-z0-9][A-Za-z0-9._-]{0,63}){0,9})$/.test(d.documentRoot.trim() || '.')) out.push('document_root')
  if (d.website && d.urlAs.trim() !== '' && !/^[A-Z][A-Z0-9_]{0,63}$/.test(d.urlAs.trim())) out.push('url_as')
  if (d.database) {
    if (!/^[A-Z][A-Z0-9_]{0,63}$/.test(d.as.trim())) out.push('as')
    else if (inputKeys.includes(d.as.trim())) out.push('as_is_input')
    const used = [...d.format.matchAll(/\{([A-Za-z_]*)\}/g)].map((m) => m[1])
    if (used.some((p) => !(STACK_PLACEHOLDERS as readonly string[]).includes(p)) || !used.includes('password')) out.push('format')
    for (const v of [d.minVersion, d.version]) if (v.trim() !== '' && !/^\d{1,3}(\.\d{1,3}){0,2}$/.test(v.trim())) { out.push('version'); break }
  }
  return out
}

export interface Draft {
  name: string
  description: string
  icon: string
  category: S['StoreCategory']
  visibility: { mode: S['StoreVisibilityMode']; planIds: string[] }
  pricing: PricingDraft
  source: SourceDraft
  inputs: InputField[]
  permissions: string[]
  egress: string[]
  resources: { memoryMB: number; diskGB: number; cpu: number }
  scripts: Record<Phase, string>
  timeoutSeconds: number
  stack: StackDraft
  changelog: string
}

const emptySource = (): SourceDraft => ({
  type: 'script', gitUrl: '', gitRef: '', imageName: '', imageDigest: '', composeDigest: '', composeImages: '',
  package: '', version: '', integrity: '', registry: '', snapshot: '', suite: '', sha256: '', image: emptyImage(),
})

export function sourceDraft(src: Record<string, unknown> | null | undefined): SourceDraft {
  const d = emptySource()
  if (!src) return d
  const s = src as Record<string, any> // eslint-disable-line @typescript-eslint/no-explicit-any
  if (s.type === 'npm') Object.assign(d, { type: 'npm', package: s.package ?? '', version: s.version ?? '', integrity: s.integrity ?? '', registry: s.registry ?? '' })
  else if (s.type === 'apt') Object.assign(d, { type: 'apt', package: s.package ?? '', version: s.version ?? '', snapshot: s.snapshot ?? '', sha256: s.sha256 ?? '', suite: s.suite ?? '' })
  else if (s.type === 'image') Object.assign(d, { type: 'image', image: imageDraftFrom(s) })
  else if (s.type === 'compose') Object.assign(d, { type: 'compose', composeDigest: s.digest ?? '', composeImages: (s.images ?? []).map((i: { name: string; digest: string }) => `${i.name} ${i.digest}`).join('\n') })
  else Object.assign(d, { type: 'script', gitUrl: s.git?.url ?? '', gitRef: s.git?.ref ?? '', imageName: s.image?.name ?? '', imageDigest: s.image?.digest ?? '' })
  return d
}

function imageDraftFrom(s: Record<string, any>): ImageDraft { // eslint-disable-line @typescript-eslint/no-explicit-any
  const h = s.healthCheck ?? {}
  return {
    name: s.image?.name ?? '', tag: s.image?.tag ?? '', digest: s.image?.digest ?? '', trust: IMAGE_TRUST.includes(s.image?.trust) ? s.image.trust : 'community',
    ports: (s.ports ?? []).map((p: Record<string, any>) => ({ name: p.name ?? '', proto: p.proto ?? 'tcp', containerPort: String(p.containerPort ?? ''), public: !!p.public, publicPort: p.publicPort ? String(p.publicPort) : '', upstream: p.upstream ?? '' })), // eslint-disable-line @typescript-eslint/no-explicit-any
    volumes: (s.volumes ?? []).map((v: Record<string, any>) => ({ name: v.name ?? '', path: v.path ?? '', sizeGB: String(v.sizeGB ?? '') })), // eslint-disable-line @typescript-eslint/no-explicit-any
    env: Object.entries(s.env ?? {}).map(([name, v]) => ({ name, input: (v as { input?: string }).input ?? '', default: (v as { default?: string }).default ?? '' })),
    memoryMB: String(s.resources?.memoryMB ?? ''), diskGB: String(s.resources?.diskGB ?? ''), cpu: String(s.resources?.cpu ?? ''),
    egress: (s.network?.egress ?? []).join('\n'),
    healthKind: h.tcp ? 'tcp' : h.path ? 'path' : 'none', healthValue: h.tcp ? String(h.tcp) : h.path ?? '',
    tlsInsecureInternal: !!s.tlsInsecureInternal,
  }
}

/** The API shape of an image draft (`StoreItemSourceImage`); the unresolved digest is sent as it is and refused by the server (never guessed). */
export function imageBody(d: ImageDraft): S['StoreItemSource'] {
  const text = (v: string) => v.trim()
  return {
    type: 'image',
    image: { name: text(d.name), ...(text(d.tag) ? { tag: text(d.tag) } : {}), ...(text(d.digest) ? { digest: text(d.digest) } : {}), trust: d.trust },
    ports: d.ports.map((p) => ({ name: text(p.name), proto: p.proto, containerPort: Number(p.containerPort), public: p.public, ...(p.public && p.publicPort ? { publicPort: Number(p.publicPort) } : {}), ...(p.upstream ? { upstream: p.upstream } : {}) })),
    volumes: d.volumes.map((v) => ({ name: text(v.name), path: text(v.path), sizeGB: Number(v.sizeGB) })),
    env: Object.fromEntries(d.env.filter((e) => e.name.trim()).map((e) => [text(e.name), { ...(text(e.input) ? { input: text(e.input) } : {}), ...(e.default !== '' ? { default: e.default } : {}) }])),
    resources: { memoryMB: Number(d.memoryMB), diskGB: Number(d.diskGB), cpu: Number(d.cpu) },
    network: { egress: d.egress.split('\n').map((l) => l.trim()).filter(Boolean) },
    tlsInsecureInternal: d.tlsInsecureInternal,
    ...(d.healthKind === 'tcp' ? { healthCheck: { tcp: Number(d.healthValue) } } : d.healthKind === 'path' ? { healthCheck: { path: text(d.healthValue) } } : {}),
  } as unknown as S['StoreItemSource']
}

/** The API shape of a source draft. */
export function sourceBody(d: SourceDraft): S['StoreItemSource'] {
  switch (d.type) {
    case 'image': return imageBody(d.image)
    case 'npm': return { type: 'npm', package: d.package, version: d.version, integrity: d.integrity, ...(d.registry ? { registry: d.registry } : {}) }
    case 'apt': return { type: 'apt', package: d.package, version: d.version, snapshot: d.snapshot, sha256: d.sha256, ...(d.suite ? { suite: d.suite } : {}) }
    case 'compose': return {
      type: 'compose', digest: d.composeDigest,
      images: d.composeImages.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [name, digest] = l.split(/\s+/); return { name, digest: digest ?? '' } }),
    }
    default: return { type: 'script', ...(d.gitUrl ? { git: { url: d.gitUrl, ref: d.gitRef } } : {}), ...(d.imageName ? { image: { name: d.imageName, digest: d.imageDigest } } : {}) } as S['StoreItemSource']
  }
}

export function draftFrom(d: Detail): Draft {
  const h = d.head
  const scripts = {} as Record<Phase, string>
  for (const p of PHASES) scripts[p] = h.scripts[p] ?? ''
  return {
    name: d.name, description: d.description ?? '', icon: d.icon ?? '', category: d.category, visibility: { mode: d.visibility.mode, planIds: [...d.visibility.planIds] },
    pricing: pricingDraft(d.pricing),
    source: sourceDraft(h.source as unknown as Record<string, unknown>), inputs: h.inputs.map((i) => ({ ...i, options: i.options ? [...i.options] : undefined })),
    permissions: [...(h.permissions ?? [])], egress: [...(h.egress ?? [])],
    resources: { memoryMB: h.resources.memoryMB ?? 0, diskGB: h.resources.diskGB ?? 0, cpu: h.resources.cpu ?? 0 },
    scripts, timeoutSeconds: h.timeoutSeconds, stack: stackDraft(h.stack), changelog: h.changelog ?? '',
  }
}

export const clone = <T>(v: T): T => JSON.parse(JSON.stringify(v)) as T

/** Only what changed against the loaded state (a `PATCH` body). Scripts go per phase; an emptied script is sent as `null`. */
export function patchBody(draft: Draft, base: Draft): S['StoreItemUpdate'] {
  const body: Record<string, unknown> = {}
  const differs = (a: unknown, b: unknown) => JSON.stringify(a) !== JSON.stringify(b)
  if (draft.name !== base.name) body.name = draft.name
  if (draft.description !== base.description) body.description = draft.description || null
  if (draft.icon !== base.icon) body.icon = draft.icon || null
  if (draft.category !== base.category) body.category = draft.category
  if (differs(draft.visibility, base.visibility)) body.visibility = draft.visibility
  if (differs(draft.pricing, base.pricing)) { const p = pricingBody(draft.pricing); if (p) body.pricing = p }
  if (differs(draft.source, base.source)) body.source = sourceBody(draft.source)
  if (differs(draft.inputs, base.inputs)) body.inputs = draft.inputs.map((i) => ({ ...i, options: i.type === 'select' ? i.options ?? [] : undefined, default: i.default === '' ? null : i.default, links: cleanLinks(i.links) }))
  if (differs(draft.permissions, base.permissions)) body.permissions = draft.permissions
  if (differs(draft.egress, base.egress)) body.egress = draft.egress
  if (differs(draft.resources, base.resources)) body.resources = draft.resources
  if (differs(draft.timeoutSeconds, base.timeoutSeconds)) body.timeoutSeconds = draft.timeoutSeconds
  if (differs(draft.stack, base.stack)) body.stack = stackBody(draft.stack)
  const scripts: Record<string, string | null> = {}
  for (const p of PHASES) if (draft.scripts[p] !== base.scripts[p]) scripts[p] = draft.scripts[p].trim() === '' ? null : draft.scripts[p]
  if (Object.keys(scripts).length) body.scripts = scripts
  if (draft.changelog !== base.changelog) body.changelog = draft.changelog || null
  return body as S['StoreItemUpdate']
}

export const isDirty = (draft: Draft, base: Draft) => JSON.stringify(draft) !== JSON.stringify(base)

export interface DiffLine { kind: 'same' | 'add' | 'del'; text: string }

/** Line diff (longest common subsequence); scripts are small (at most 64 KiB), so the quadratic table is fine. */
export function lineDiff(before: string, after: string): DiffLine[] {
  const a = before === '' ? [] : before.split('\n')
  const b = after === '' ? [] : after.split('\n')
  const table: number[][] = Array.from({ length: a.length + 1 }, () => new Array<number>(b.length + 1).fill(0))
  for (let i = a.length - 1; i >= 0; i--) for (let j = b.length - 1; j >= 0; j--) table[i][j] = a[i] === b[j] ? table[i + 1][j + 1] + 1 : Math.max(table[i + 1][j], table[i][j + 1])
  const out: DiffLine[] = []
  let i = 0
  let j = 0
  while (i < a.length && j < b.length) {
    if (a[i] === b[j]) { out.push({ kind: 'same', text: a[i] }); i++; j++ }
    else if (table[i + 1][j] >= table[i][j + 1]) out.push({ kind: 'del', text: a[i++] })
    else out.push({ kind: 'add', text: b[j++] })
  }
  while (i < a.length) out.push({ kind: 'del', text: a[i++] })
  while (j < b.length) out.push({ kind: 'add', text: b[j++] })
  return out
}

export const changed = (d: DiffLine[]) => d.some((l) => l.kind !== 'same')

/** Differences of the list-like fields between two versions: what was added and removed. */
export function listDiff(before: string[], after: string[]): { added: string[]; removed: string[] } {
  return { added: after.filter((x) => !before.includes(x)), removed: before.filter((x) => !after.includes(x)) }
}

/** `host:port`, no port 25, no private targets: the client-side mirror of the server rule (the server decides). */
export function egressProblem(entry: string): string | null {
  const m = /^((\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?):([0-9]{1,5})(-([0-9]{1,5}))?$/.exec(entry)
  if (!m) return 'invalid'
  const from = Number(m[4])
  const to = m[6] ? Number(m[6]) : from
  if (from < 1 || to > 65535 || from > to) return 'invalid'
  if (from <= 25 && to >= 25) return 'port25'
  const host = m[1].toLowerCase()
  if (/^\d+\.\d+\.\d+\.\d+$/.test(host)) return /^(10\.|127\.|192\.168\.|169\.254\.|172\.(1[6-9]|2\d|3[01])\.|0\.)/.test(host) ? 'private' : null
  if (host === 'localhost' || /\.(local|localhost|internal|lan|home|corp)$/.test(host) || !host.includes('.')) return 'private'
  return null
}

/** Form values as API `inputs`: empty texts are left out (the server applies defaults or reports the missing required one). */
export function inputValues(model: Record<string, string | boolean>, fields?: { key: string; hidden?: boolean }[]): Record<string, string | boolean> {
  const hidden = new Set((fields ?? []).filter((f) => f.hidden).map((f) => f.key)) // preset by the operator: the server uses the stored default, the client sends nothing
  return Object.fromEntries(Object.entries(model).filter(([k, v]) => v !== '' && !hidden.has(k)))
}

export const MAX_LINKS = 5
/** Help links are `https` only (the server refuses everything else, so `javascript:` never reaches a page). */
export const isHttpsUrl = (u: string): boolean => {
  try { const x = new URL(u); return x.protocol === 'https:' && x.host !== '' && !x.username && !x.password } catch { return false }
}
/** Rows the operator left empty are dropped; an input without links sends nothing. */
export const cleanLinks = (links: InputLink[] | undefined): InputLink[] | undefined => {
  const out = (links ?? []).filter((l) => l.label.trim() !== '' || l.url.trim() !== '').map((l) => ({ label: l.label.trim(), url: l.url.trim() }))
  return out.length ? out : undefined
}

export const newInput = (): InputField => ({ key: '', type: 'text', label: '', hint: '', help: '', example: '', required: false, default: null, hidden: false })
