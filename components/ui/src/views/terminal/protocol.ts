/**
 * Web terminal protocol (`TerminalSession`, subprotocol `nexus.terminal.v1`):
 * binary frames = raw PTY data, text frames = JSON control messages.
 */
export const TERMINAL_SUBPROTOCOL = 'nexus.terminal.v1'

export type ClosedReason = 'idle' | 'max_time' | 'closed_by_user' | 'closed_by_admin' | 'node_offline' | 'policy'

export type ServerControl =
  | { type: 'pong' }
  | { type: 'warning'; key: string; params?: Record<string, unknown> }
  | { type: 'closed'; reason: ClosedReason }

const REASONS: readonly string[] = ['idle', 'max_time', 'closed_by_user', 'closed_by_admin', 'node_offline', 'policy']

function clamp(n: number, lo: number, hi: number): number {
  return Math.min(hi, Math.max(lo, Math.round(Number.isFinite(n) ? n : lo)))
}

/** Sizes are kept within the API limits (cols 20-500, rows 5-200). */
export const encodeResize = (cols: number, rows: number): string => JSON.stringify({ type: 'resize', cols: clamp(cols, 20, 500), rows: clamp(rows, 5, 200) })
export const encodePing = (): string => JSON.stringify({ type: 'ping' })

/** Keyboard input goes out as a binary frame (UTF-8). */
export const encodeInput = (data: string): Uint8Array => new TextEncoder().encode(data)

/** Parses a text frame; unknown or malformed messages give null (they are ignored, never shown). */
export function parseControl(text: string): ServerControl | null {
  let m: unknown
  try { m = JSON.parse(text) } catch { return null }
  if (!m || typeof m !== 'object') return null
  const o = m as Record<string, unknown>
  if (o.type === 'pong') return { type: 'pong' }
  if (o.type === 'warning' && typeof o.key === 'string') return { type: 'warning', key: o.key, params: (o.params as Record<string, unknown> | undefined) ?? undefined }
  if (o.type === 'closed' && typeof o.reason === 'string') return { type: 'closed', reason: (REASONS.includes(o.reason) ? o.reason : 'policy') as ClosedReason }
  return null
}

/** `wss://` (or `ws://` for local development) only; a relative `/ws/terminal/<token>` is resolved against the page origin. */
export function resolveWsUrl(wsUrl: string, origin: { protocol: string; host: string }): string | null {
  try {
    const u = new URL(wsUrl, `${origin.protocol === 'https:' ? 'https' : 'http'}://${origin.host}`)
    if (u.protocol === 'https:') u.protocol = 'wss:'
    else if (u.protocol === 'http:') u.protocol = 'ws:'
    return u.protocol === 'wss:' || u.protocol === 'ws:' ? u.toString() : null
  } catch { return null }
}

/** Remaining time as "mm:ss" (never negative). */
export function formatRemaining(ms: number): string {
  const s = Math.max(0, Math.floor(ms / 1000))
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`
}

export type TerminalPhase = 'idle' | 'opening' | 'connecting' | 'connected' | 'unavailable' | 'closed' | 'denied'

/**
 * Socket that never opened (relay missing, refused, timeout) is "unavailable" (calm hint), a socket that was open and
 * ended without a `closed` message is "closed".
 */
export function phaseAfterSocketEnd(wasOpen: boolean, closedMessage: boolean): TerminalPhase {
  return wasOpen || closedMessage ? 'closed' : 'unavailable'
}
