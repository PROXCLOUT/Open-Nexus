/** Database administration in the browser (phpMyAdmin for MariaDB/MySQL, Adminer for PostgreSQL): the pure parts, testable without a browser. */

export type DbAdminTool = 'phpmyadmin' | 'adminer'

export interface StoredDbAdminSession { tool: DbAdminTool; url: string; expiresAt: string; readOnly: boolean }

/** Default tool per engine; null = no tool known for the engine (the button stays hidden) */
export function toolForEngine(engine: string | undefined | null): DbAdminTool | null {
  if (engine === 'mariadb' || engine === 'mysql') return 'phpmyadmin'
  if (engine === 'postgres') return 'adminer'
  return null
}

/** The button is offered for a running database of an engine with a tool, to people who may use it */
export function canOpenDbAdmin(opts: { kind: string; status: string; engine?: string | null; allowed: boolean }): boolean {
  return opts.allowed && opts.kind === 'database' && opts.status === 'online' && toolForEngine(opts.engine) !== null
}

/** Only an address of the edge is ever opened: a path below /dbadmin/ (no scheme, no host, no way out) */
export function safeDbAdminUrl(url: string | undefined | null): string | null {
  // relative (dev relay) or https on a hostname of the environment, which the edge routes to the cell; nothing else
  return typeof url === 'string' && /^(https:\/\/[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)?\/dbadmin\/[A-Za-z0-9_-]{16,}\/$/.test(url) ? url : null
}

export function isSessionActive(s: Pick<StoredDbAdminSession, 'expiresAt'> | null | undefined, now = Date.now()): boolean {
  if (!s) return false
  const end = Date.parse(s.expiresAt)
  return Number.isFinite(end) && end > now
}

const key = (serviceId: string) => `nexus.dbadmin.${serviceId}`

/** The address of a running session is kept in this tab only (sessionStorage) so that the page can say "active until" after a reload; failures are ignored */
export function loadSession(serviceId: string, now = Date.now()): StoredDbAdminSession | null {
  try {
    const raw = sessionStorage.getItem(key(serviceId))
    if (!raw) return null
    const s = JSON.parse(raw) as StoredDbAdminSession
    if (isSessionActive(s, now) && safeDbAdminUrl(s.url) !== null) return s
    sessionStorage.removeItem(key(serviceId))
  } catch { /* storage unavailable or damaged */ }
  return null
}

export function saveSession(serviceId: string, s: StoredDbAdminSession) {
  try { sessionStorage.setItem(key(serviceId), JSON.stringify(s)) } catch { /* ignore */ }
}

export function clearSession(serviceId: string) {
  try { sessionStorage.removeItem(key(serviceId)) } catch { /* ignore */ }
}
