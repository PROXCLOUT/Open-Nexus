import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.fn()
vi.mock('../api/client', async (importOriginal) => ({ ...(await importOriginal<typeof import('../api/client')>()), api: { GET: (...a: unknown[]) => get(...a), POST: vi.fn() } }))

import { i18n, setLocale } from '../i18n'
import { ApiError, errorMessage } from '../composables/useApi'
import { implicitMention, insertMention, mentionAt, searchMentions, stillMentioned } from '../composables/assistantMentions'
import { ABILITIES, LIMITS, suggestionKeys } from '../composables/assistantSuggestions'
import { parseSse, streamAsk } from '../composables/assistantStream'

const page = (items: unknown[]) => ({ data: { items, total: items.length, page: 1, perPage: 6 }, error: undefined, response: new Response(null, { status: 200 }) })

beforeAll(async () => { await setLocale('de') })
beforeEach(() => { get.mockReset() })

describe('@ mention trigger', () => {
  it('opens for an @ at the start or after whitespace, with the word typed so far', () => {
    expect(mentionAt('@', 1)).toEqual({ start: 0, query: '' })
    expect(mentionAt('Was ist mit @sho', 16)).toEqual({ start: 12, query: 'sho' })
    expect(mentionAt('@a und mehr', 2)).toEqual({ start: 0, query: 'a' })
  })
  it('does not open inside an e-mail address or after a finished word', () => {
    expect(mentionAt('mail an a@b.de', 14)).toBeNull()
    expect(mentionAt('@shop und dann', 14)).toBeNull()
    expect(mentionAt('kein at', 7)).toBeNull()
  })
  it('inserts the name as a chip text and keeps the caret behind it', () => {
    const tr = mentionAt('Status von @sh', 14)!
    const next = insertMention('Status von @sh', tr, 'Mein Shop')
    expect(next.text).toBe('Status von @Mein_Shop ')
    expect(next.caret).toBe(next.text.length)
  })
  it('drops mentions whose text the person deleted', () => {
    const shop = { type: 'project' as const, id: 'p1', label: 'Mein Shop' }
    const blog = { type: 'service' as const, id: 's1', label: 'blog' }
    expect(stillMentioned('Frage zu @Mein_Shop und @blog', [shop, blog])).toEqual([shop, blog])
    expect(stillMentioned('Frage zu @blog', [shop, blog])).toEqual([blog])
  })
})

describe('what the page tells the assistant', () => {
  it('a project, environment or domain page becomes a mention, a service or subscription page the scope', () => {
    expect(implicitMention({ type: 'project', id: 'p1' })).toEqual({ mention: { type: 'project', id: 'p1' } })
    expect(implicitMention({ type: 'environment', id: 'e1' })).toEqual({ mention: { type: 'environment', id: 'e1' } })
    expect(implicitMention({ type: 'service', id: 's1' })).toEqual({ scope: { serviceId: 's1' } })
    expect(implicitMention({ type: 'subscription', id: 'u1' })).toEqual({ scope: { subscriptionId: 'u1' } })
    expect(implicitMention({ type: 'customer', id: 'c1' })).toBeNull()
    expect(implicitMention(null)).toBeNull()
  })
})

describe('mention search', () => {
  it('searches projects, services and domains with the existing list endpoints and tells databases from services', async () => {
    get.mockImplementation(async (path: string) => {
      if (path === '/projects') return page([{ id: 'p1', name: 'Shop' }])
      if (path === '/projects/{projectId}/environments') return page([{ id: 'e1', name: 'production' }])
      if (path === '/services') return page([{ id: 's1', name: 'web', kind: 'website' }, { id: 's2', name: 'db', kind: 'database' }])
      if (path === '/domains') return page([{ id: 'd1', hostname: 'shop.example' }])
      throw new Error(path)
    })
    const all = await searchMentions('s')
    expect(all.map((m) => `${m.type}:${m.label}`)).toEqual(['project:Shop', 'environment:production', 'service:web', 'database:db', 'domain:shop.example'])
    expect(get).toHaveBeenCalledWith('/projects', { params: { query: { q: 's', perPage: 6 } } })
    expect((await searchMentions('s', 'database')).map((m) => m.label)).toEqual(['db'])
    expect((await searchMentions('s', 'service')).map((m) => m.label)).toEqual(['web'])
  })
  it('one failing list does not hide the others', async () => {
    get.mockImplementation(async (path: string) => {
      if (path === '/domains') throw new Error('boom')
      return path === '/services' ? page([{ id: 's1', name: 'web', kind: 'app' }]) : page([])
    })
    expect((await searchMentions('')).map((m) => m.label)).toEqual(['web'])
  })
})

describe('suggestion chips', () => {
  it('depend on the page and every key has a text in all languages', async () => {
    expect(suggestionKeys('service')).toEqual(['service_slow', 'service_errors', 'service_logs'])
    expect(suggestionKeys('project')).toContain('project_what')
    expect(suggestionKeys(null)).toEqual(['global_count', 'global_attention', 'global_can'])
    for (const lang of ['de', 'en', 'fr', 'es'] as const) {
      await setLocale(lang)
      const keys = (['service', 'project', 'environment', 'domain', 'subscription', null] as const).flatMap((c) => suggestionKeys(c))
      for (const k of keys) expect(i18n.global.te(`assistant.sugg.${k}`), `${lang} ${k}`).toBe(true)
      for (const a of ABILITIES) expect(i18n.global.te(`assistant.ab.${a.id}`), `${lang} ab.${a.id}`).toBe(true)
      for (const l of LIMITS) expect(i18n.global.te(`assistant.limit.${l}`), `${lang} limit.${l}`).toBe(true)
    }
    await setLocale('de')
    expect(i18n.global.t('assistant.sugg.service_slow')).toBe('Warum ist der Dienst langsam?')
    expect(i18n.global.t('assistant.sugg.global_count')).toBe('Wie viele Projekte gibt es?')
  }, 30_000)
  it('the tools list only promises what the backend loads', () => {
    expect(ABILITIES.map((a) => a.id)).toEqual(['overview', 'mention', 'docs', 'status', 'logs', 'plan'])
    expect(ABILITIES.find((a) => a.id === 'logs')?.needs).toBe('service') // logs come only with a service scope, not with an @-mention
  })
})

describe('SSE parsing', () => {
  it('returns complete events and keeps the unfinished rest for the next chunk', () => {
    const a = parseSse('data: {"type":"ping"}\n\ndata: {"type":"delta","text":"Hal')
    expect(a.events).toEqual([{ type: 'ping' }])
    const b = parseSse(a.rest + 'lo"}\n\n: keep-alive\n\ndata: not json\n\n')
    expect(b.events).toEqual([{ type: 'delta', text: 'Hallo' }])
    expect(b.rest).toBe('')
  })
})

function sse(...chunks: string[]): Response {
  const enc = new TextEncoder()
  return new Response(new ReadableStream({ start(c) { chunks.forEach((x) => c.enqueue(enc.encode(x))); c.close() } }), { status: 200, headers: { 'Content-Type': 'text/event-stream' } })
}
const answer = { answer: 'Zwei Projekte.', evidence: [], plan: null, model: { id: 'm', displayName: 'Llama', location: 'local' } }

describe('streaming the answer', () => {
  it('hands every piece to the panel as it arrives and resolves with the full answer', async () => {
    const seen: string[] = []
    const fetcher = vi.fn(async () => sse('data: {"type":"ping"}\n\ndata: {"type":"delta","text":"Zwei "}\n\nda', 'ta: {"type":"delta","text":"Projekte."}\n\n', `data: ${JSON.stringify({ type: 'done', answer })}\n\n`))
    const result = await streamAsk({ question: 'Wie viele Projekte gibt es?', mentions: [{ type: 'project', id: 'p1' }] }, { onDelta: (d) => seen.push(d), fetcher: fetcher as never })
    expect(seen).toEqual(['Zwei ', 'Projekte.'])
    expect(result.answer).toBe('Zwei Projekte.')
    const [url, init] = fetcher.mock.calls[0] as unknown as [string, RequestInit]
    expect(url).toBe('/api/v1/assistant/ask/stream')
    expect(JSON.parse(init.body as string)).toEqual({ question: 'Wie viele Projekte gibt es?', mentions: [{ type: 'project', id: 'p1' }] })
  })
  it('an error event becomes the real error text, not a generic one', async () => {
    const fetcher = async () => sse('data: {"type":"delta","text":"Zwei"}\n\ndata: {"type":"error","status":502,"code":"ai.provider_unreachable","params":{}}\n\n')
    const err = await streamAsk({ question: 'x' }, { onDelta: () => {}, fetcher: fetcher as never }).catch((e) => e)
    expect(err).toBeInstanceOf(ApiError)
    expect(errorMessage(err)).toBe('Der KI-Anbieter ist nicht erreichbar.')
  })
  it('a refusal before the stream is the ordinary problem', async () => {
    const fetcher = async () => new Response(JSON.stringify({ code: 'ai.no_model', title: 'x', status: 409 }), { status: 409, headers: { 'Content-Type': 'application/problem+json' } })
    const err = await streamAsk({ question: 'x' }, { onDelta: () => {}, fetcher: fetcher as never }).catch((e) => e)
    expect(errorMessage(err)).toBe('Für Sie ist kein KI-Modell zugewiesen.')
  })
  it('a stream that ends without the final event is reported, never shown as complete', async () => {
    const fetcher = async () => sse('data: {"type":"delta","text":"Zw"}\n\n')
    const err = await streamAsk({ question: 'x' }, { onDelta: () => {}, fetcher: fetcher as never }).catch((e) => e)
    expect(errorMessage(err)).toContain('unterbrochen')
  })
  it('a server without the stream still answers: one piece, then the answer', async () => {
    const seen: string[] = []
    const fetcher = async () => new Response(JSON.stringify(answer), { status: 200, headers: { 'Content-Type': 'application/json' } })
    expect((await streamAsk({ question: 'x' }, { onDelta: (d) => seen.push(d), fetcher: fetcher as never })).answer).toBe('Zwei Projekte.')
    expect(seen).toEqual(['Zwei Projekte.'])
  })
  it('stopping aborts the request', async () => {
    const controller = new AbortController()
    const fetcher = vi.fn(async (_u: string, init: RequestInit) => { if (init.signal?.aborted) throw new DOMException('aborted', 'AbortError'); return sse('data: {"type":"ping"}\n\n') })
    controller.abort()
    await expect(streamAsk({ question: 'x' }, { onDelta: () => {}, signal: controller.signal, fetcher: fetcher as never })).rejects.toThrow('aborted')
  })
})
