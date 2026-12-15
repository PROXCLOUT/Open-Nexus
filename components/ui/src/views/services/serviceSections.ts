/**
 * Which sections (sidebar entries / tabs) a service has. ONE derivation for every view that shows the service sidebar (the service page and the
 * files/terminal page), so the entries are the same wherever you are: they depend only on the kind and runtime of the loaded service, never on
 * the route. Before the service has loaded nothing is offered, so an entry never shows up and disappears again.
 */
export interface SectionSubject {
  kind: string
  /** Image services (ADR-0028) carry `catalog.image`; their files are not reachable (no file access into the instance) */
  runtime?: { kind?: string } | null
  catalog?: { catalogId?: string; image?: unknown } | null
  /** Stack membership (ADR-0018, stack addendum): the template service is the `app` and lists its members; a member points back */
  stack?: { role?: string; appServiceId?: string; members?: { id: string; role: string; kind?: string }[] } | null
}

/** The template service of a stack ("KIWI" as one application): it shows the tabs of its website and database */
/**
 * A stack app that runs its own program (store source `binary`, e.g. Lodestone core + dashboard website): its log and its address
 * are its own, not the website's. Real host 2026-12-03: the Lodestone setup key was not to be found, the log tab showed the website.
 */
export function stackAppRunsItself(s: SectionSubject | null | undefined): boolean {
  return isStackApp(s) && s?.runtime?.kind === 'binary'
}

export function isStackApp(s: SectionSubject | null | undefined): boolean {
  return s?.stack?.role === 'app'
}

/** A website or database that was created with a store template's stack: belongs to an app (shown grouped under it) */
export function isStackMember(s: SectionSubject | null | undefined): boolean {
  return s?.stack?.role === 'website' || s?.stack?.role === 'database'
}

/** The member of a stack app with this role, if it still exists */
export function stackMember(s: SectionSubject | null | undefined, role: 'website' | 'database'): { id: string; role: string; kind?: string } | null {
  return isStackApp(s) ? (s?.stack?.members ?? []).find((m) => m.role === role) ?? null : null
}

/** The web member of a stack app has PHP settings only when it is a website: a store template can also bring a Node.js app (kind `app`) in that place */
export function stackPhpMember(s: SectionSubject | null | undefined): { id: string; role: string; kind?: string } | null {
  const m = stackMember(s, 'website')
  return m && (m.kind === undefined || m.kind === 'website') ? m : null
}

/** A website that runs PHP (php-fpm): the only kind with PHP settings (version, extensions, php.ini, document root of a PHP app) */
export function isPhpWebsite(s: SectionSubject | null | undefined): boolean {
  return !!s && s.kind === 'website' && ['php', 'php-legacy'].includes(s.runtime?.kind ?? '')
}

/** Sections of the service context that do not apply to this service (the sidebar leaves them out) */
export function hiddenServiceSections(s: SectionSubject | null | undefined): string[] {
  if (isStackApp(s)) return ['deployments'] // the app itself runs no workload: its website deploys
  if (s?.catalog?.image) return ['files']
  return s?.kind === 'database' ? ['deployments', 'env', 'domains', 'files', 'terminal'] : []
}

/** Opt-in sections (`optIn` in `navContext.ts`) the loaded service offers */
export function offeredServiceSections(s: SectionSubject | null | undefined): string[] {
  if (isStackApp(s)) return [...(stackPhpMember(s) ? ['php'] : []), ...(stackMember(s, 'database') ? ['database'] : [])]
  return isPhpWebsite(s) ? ['php'] : []
}

export interface TabContext { can: (...needed: string[]) => boolean; simple: boolean }

/** Tab ids of the service page in order; the first is the default. Unknown ids in the URL fall back to it (`activeSection`). */
export function serviceTabs(s: SectionSubject | null | undefined, ctx: TabContext): string[] {
  const technical = !ctx.simple
  const database = s?.kind === 'database'
  if (isStackApp(s)) {
    // the app shows what its members offer: PHP and settings of the website, the database panel; the app has no deployments of its own
    return [
      'overview',
      ...(technical && ctx.can('service.logs') && stackMember(s, 'website') ? ['logs'] : []),
      ...(technical && ctx.can('service.env.read') ? ['env'] : []),
      'domains',
      ...(stackPhpMember(s) && ctx.can('php.read') ? ['php'] : []),
      ...(stackMember(s, 'database') ? ['database'] : []),
      'settings',
    ]
  }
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
  if (isStackApp(s)) return null // its website member has the document root
  if (s.kind === 'catalog' && (s.catalog?.catalogId ?? '').startsWith('local.')) return 'script'
  return 'app'
}

/**
 * Puts the members of a stack directly under their app within a list page (stable otherwise). Members whose app is not on the page stay where
 * they are; the server lists by name, so an app and its members are on one page most of the time.
 */
export function groupByStack<T extends { id: string; stack?: { role?: string; appServiceId?: string } | null }>(items: readonly T[]): T[] {
  const ids = new Set(items.filter((i) => i.stack?.role === 'app').map((i) => i.id))
  const under = (i: T) => (i.stack && i.stack.role !== 'app' && i.stack.appServiceId && ids.has(i.stack.appServiceId) ? i.stack.appServiceId : null)
  const out: T[] = []
  for (const item of items) {
    if (under(item)) continue
    out.push(item)
    if (item.stack?.role === 'app') out.push(...items.filter((m) => under(m) === item.id))
  }
  return out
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
