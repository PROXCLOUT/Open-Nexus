/** Server-Sent Events over fetch (EventSource cannot send the bearer token), with resume via `Last-Event-ID`. */
export interface SseMessage { id?: string; event: string; data: string }

/** Splits a buffer into complete messages (blocks end with a blank line) and the incomplete rest. */
export function parseSse(buf: string): { messages: SseMessage[]; rest: string } {
  const normalized = buf.replace(/\r\n/g, '\n')
  const blocks = normalized.split('\n\n')
  const rest = blocks.pop() ?? ''
  const messages: SseMessage[] = []
  for (const block of blocks) {
    let id: string | undefined
    let event = 'message'
    const data: string[] = []
    for (const line of block.split('\n')) {
      if (!line || line.startsWith(':')) continue
      const i = line.indexOf(':')
      const field = i < 0 ? line : line.slice(0, i)
      const value = i < 0 ? '' : line.slice(i + 1).replace(/^ /, '')
      if (field === 'id') id = value
      else if (field === 'event') event = value
      else if (field === 'data') data.push(value)
    }
    if (data.length || id !== undefined) messages.push({ id, event, data: data.join('\n') })
  }
  return { messages, rest }
}

export type SseState = 'connecting' | 'open' | 'reconnecting' | 'unavailable' | 'closed'
export interface SseOptions {
  url: (lastEventId: string | null) => string
  headers?: () => Record<string, string>
  onMessage: (m: SseMessage) => void
  onState?: (s: SseState, info?: { status?: number }) => void
  fetchFn?: typeof fetch
  /** Reconnect delay in ms for attempt n (1-based); injectable for tests. */
  delay?: (attempt: number) => number
  maxAttempts?: number
}

export const defaultDelay = (n: number) => Math.min(15_000, 500 * 2 ** (n - 1))

/**
 * Opens the stream and reconnects with the last seen event id (`Last-Event-ID` header and `lastEventId` query, as the
 * contract allows both). 4xx/501 (not available, forbidden, limit) ends the session as `unavailable` without retrying.
 * An `end` event (token expired) stops reconnecting as well.
 */
export function openSse(o: SseOptions) {
  const fetchFn = o.fetchFn ?? ((...a: Parameters<typeof fetch>) => fetch(...a))
  const delay = o.delay ?? defaultDelay
  const ctl = new AbortController()
  let lastId: string | null = null
  let stopped = false

  async function run() {
    let attempt = 0
    while (!stopped) {
      o.onState?.(attempt === 0 ? 'connecting' : 'reconnecting')
      try {
        const res = await fetchFn(o.url(lastId), {
          headers: { Accept: 'text/event-stream', ...(lastId ? { 'Last-Event-ID': lastId } : {}), ...(o.headers?.() ?? {}) },
          signal: ctl.signal,
        })
        const ct = res.headers.get('content-type') ?? ''
        if (!res.ok || !res.body || !ct.includes('text/event-stream')) { o.onState?.('unavailable', { status: res.status }); return }
        attempt = 0
        o.onState?.('open')
        const reader = res.body.getReader()
        const dec = new TextDecoder()
        let buf = ''
        for (;;) {
          const { value, done } = await reader.read()
          if (done) break
          const parsed = parseSse(buf + dec.decode(value, { stream: true }))
          buf = parsed.rest
          for (const m of parsed.messages) {
            if (m.id) lastId = m.id
            if (m.event === 'end') { stopped = true; o.onState?.('closed'); return }
            o.onMessage(m)
          }
        }
      } catch {
        if (stopped) return
      }
      if (stopped) return
      attempt++
      if (o.maxAttempts && attempt > o.maxAttempts) { o.onState?.('unavailable'); return }
      await new Promise((r) => setTimeout(r, delay(attempt)))
    }
  }
  void run()
  return {
    get lastEventId() { return lastId },
    close() { stopped = true; ctl.abort(); o.onState?.('closed') },
  }
}
