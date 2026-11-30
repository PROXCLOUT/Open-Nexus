import { ApiError } from '@/composables/useApi'
import { getToken } from '@/api/client'
import type { S } from '@/api/types'

/** A `mentions` entry of the question (the server loads its data only if the person may read it). */
export type AssistantMention = S['AssistantMention']
export interface AskBody { question: string; conversationId?: string; context?: { serviceId?: string; subscriptionId?: string; view?: 'world'; filters?: Record<string, unknown> }; mentions?: AssistantMention[] }
type StreamEvent = { type: 'delta'; text: string } | { type: 'ping' } | { type: 'done'; answer: S['AssistantAnswer'] } | { type: 'error'; status?: number; code?: string; params?: Record<string, never> }

/** Splits an SSE buffer into complete `data:` events; the unfinished rest is returned for the next chunk. */
export function parseSse(buffer: string): { events: StreamEvent[]; rest: string } {
  const blocks = buffer.split('\n\n')
  const rest = blocks.pop() ?? ''
  const events: StreamEvent[] = []
  for (const block of blocks) {
    for (const line of block.split('\n')) {
      if (!line.startsWith('data:')) continue // comments (": keep-alive") and other fields are ignored
      try { events.push(JSON.parse(line.slice(5).trim()) as StreamEvent) } catch { /* a broken line is skipped, the final `done` still carries the whole answer */ }
    }
  }
  return { events, rest }
}

export interface StreamOptions { signal?: AbortSignal; onDelta: (text: string) => void; fetcher?: typeof fetch }

/**
 * Asks the assistant and streams the answer (`POST /assistant/ask/stream`): `onDelta` gets each piece, the promise resolves with the complete
 * `AssistantAnswer` (evidence, plan, model). Errors are `ApiError`s with the real code, so `errorMessage()` says what happened.
 */
export async function streamAsk(body: AskBody, { signal, onDelta, fetcher = (...a) => globalThis.fetch(...a) }: StreamOptions): Promise<S['AssistantAnswer']> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json', Accept: 'text/event-stream, application/json, application/problem+json' }
  const token = getToken()
  if (token) headers.Authorization = `Bearer ${token}`
  const response = await fetcher('/api/v1/assistant/ask/stream', { method: 'POST', headers, body: JSON.stringify(body), signal })
  if (!response.ok) throw await problemOf(response)
  const type = response.headers.get('Content-Type') ?? ''
  if (!type.includes('text/event-stream') || !response.body) {
    // a server without the stream: the ordinary answer
    const answer = (await response.json()) as S['AssistantAnswer']
    onDelta(answer.answer)
    return answer
  }
  const reader = response.body.getReader()
  const decoder = new TextDecoder()
  let buffer = ''
  let answer: S['AssistantAnswer'] | undefined
  for (;;) {
    const { value, done } = await reader.read()
    buffer += decoder.decode(value, { stream: !done })
    const parsed = parseSse(done ? buffer + '\n\n' : buffer)
    buffer = parsed.rest
    for (const event of parsed.events) {
      if (event.type === 'delta') onDelta(event.text)
      else if (event.type === 'done') answer = event.answer
      else if (event.type === 'error') throw new ApiError({ type: 'about:blank', status: event.status ?? 502, title: event.code ?? 'error.unknown', code: event.code ?? 'error.unknown', params: event.params })
    }
    if (done) break
  }
  if (!answer) throw new ApiError({ type: 'about:blank', status: 502, title: 'ai.stream_cut', code: 'ai.stream_cut' })
  return answer
}

async function problemOf(response: Response): Promise<ApiError> {
  let p: Partial<S['Problem']> = {}
  try { p = (await response.json()) as Partial<S['Problem']> } catch { /* no problem body */ }
  return new ApiError({ type: 'about:blank', status: response.status, title: p.title ?? response.statusText, code: p.code ?? 'error.unknown', params: p.params })
}
