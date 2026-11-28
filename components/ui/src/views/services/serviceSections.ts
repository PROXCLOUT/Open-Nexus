/**
 * Which sections (sidebar entries / tabs) a service has. ONE derivation for every view that shows the service sidebar (the service page and the
 * files/terminal page), so the entries are the same wherever you are: they depend only on the kind and runtime of the loaded service, never on
 * the route. Before the service has loaded nothing is offered, so an entry never shows up and disappears again.
 */
export interface SectionSubject {
  kind: string
  runtime?: { kind?: string } | null
  catalog?: { catalogId?: string } | null
}

/** A website that runs PHP (php-fpm): the only kind with PHP settings (version, extensions, php.ini, document root of a PHP app) */
export function isPhpWebsite(s: SectionSubject | null | undefined): boolean {
  return !!s && s.kind === 'website' && ['php', 'php-legacy'].includes(s.runtime?.kind ?? '')
}

/** Sections of the service context that do not apply to this service (the sidebar leaves them out) */
export function hiddenServiceSections(s: SectionSubject | null | undefined): string[] {
  return s?.kind === 'database' ? ['deployments', 'env', 'domains', 'files', 'terminal'] : []
}

/** Opt-in sections (`optIn` in `navContext.ts`) the loaded service offers */
export function offeredServiceSections(s: SectionSubject | null | undefined): string[] {
  return isPhpWebsite(s) ? ['php'] : []
}

export interface TabContext { can: (...needed: string[]) => boolean; simple: boolean }

/** Tab ids of the service page in order; the first is the default. Unknown ids in the URL fall back to it (`activeSection`). */
export function serviceTabs(s: SectionSubject | null | undefined, ctx: TabContext): string[] {
  const technical = !ctx.simple
  const database = s?.kind === 'database'
  return [
    'overview',
    ...(technical && s && !database && ctx.can('service.deploy') ? ['deployments'] : []),
    ...(technical && ctx.can('service.logs') ? ['logs'] : []),
    ...(technical && ctx.can('service.env.read') && s && !database ? ['env'] : []),
    ...(!database ? ['domains'] : []),
    ...(isPhpWebsite(s) && ctx.can('php.read') ? ['php'] : []),
    'settings',
  ]
}

/**
 * Why a service has no web server (so no document root, no PHP): shown in Einstellungen instead of silently leaving the section out.
 * `script` = a store template without a website of its own (catalog id `local.*`), `database`, `app` (container/app without a website workload).
 */
export type NoWebsiteReason = 'script' | 'database' | 'app'

export function noWebsiteReason(s: (SectionSubject & { website?: unknown }) | null | undefined): NoWebsiteReason | null {
  if (!s || s.kind === 'website' || s.website) return null
  if (s.kind === 'database') return 'database'
  if (s.kind === 'catalog' && (s.catalog?.catalogId ?? '').startsWith('local.')) return 'script'
  return 'app'
}

/**
 * A script-template service (older install: no website of its own) whose store item has a newer version with a stack: the person should install
 * the new version, which brings a PHP website, its database and a document root.
 */
export function newerStackVersion(
  s: { catalog?: { version?: string; stack?: unknown } | null } | null | undefined,
  item: { version: string; stack?: unknown } | null | undefined,
): boolean {
  if (!s?.catalog || !item?.stack || s.catalog.stack) return false
  const a = item.version.split('.').map((n) => Number.parseInt(n, 10) || 0)
  const b = (s.catalog.version ?? '0').split('.').map((n) => Number.parseInt(n, 10) || 0)
  for (let i = 0; i < Math.max(a.length, b.length); i++) {
    const d = (a[i] ?? 0) - (b[i] ?? 0)
    if (d !== 0) return d > 0
  }
  return false
}
