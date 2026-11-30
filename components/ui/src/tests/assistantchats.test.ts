import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'

const { calls, reply, respond } = vi.hoisted(() => {
  const calls: Array<[string, string, unknown]> = []
  const reply = vi.fn()
  const respond = (method: string) => (path: string, init?: unknown) => { calls.push([method, path, init]); return Promise.resolve(reply(method, path, init)) }
  return { calls, reply, respond }
})
vi.mock('../api/client', async (importOriginal) => ({
  ...(await importOriginal<typeof import('../api/client')>()),
  api: { GET: respond('GET'), POST: respond('POST'), PATCH: respond('PATCH'), DELETE: respond('DELETE') },
}))

import { i18n, setLocale } from '../i18n'
import { byRecent, chats, MAX_TABS, tabTitle, turnsOf, type ConversationFull } from '../composables/assistantChats'

const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) })
const answer = { answer: 'Zwei Projekte.', evidence: [], plan: null, model: { id: 'm', displayName: 'Llama', location: 'local' } }

beforeAll(async () => { await setLocale('de') })
beforeEach(() => { calls.length = 0; reply.mockReset() })

describe('chat tabs', () => {
  it('rebuilds the turns of a stored chat with their own context and mentions', () => {
    const c = {
      id: 'c1', title: 'Shop', createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z', turnCount: 2,
      turns: [
        { question: 'Wie viele Projekte?', mentions: [], context: {}, answer },
        { question: 'Und @blog?', mentions: [{ type: 'service', id: 's1', label: 'blog' }], context: { serviceId: 's1', view: 'world', filters: { x: 1 } }, answer },
      ],
    } as unknown as ConversationFull
    const [first, second] = turnsOf(c)
    expect(first).toMatchObject({ question: 'Wie viele Projekte?', text: 'Zwei Projekte.', mentions: [], body: { question: 'Wie viele Projekte?' } })
    expect(first!.body.context).toBeUndefined()
    expect(second!.mentions).toEqual([{ type: 'service', id: 's1', label: 'blog' }])
    expect(second!.body).toEqual({ question: 'Und @blog?', context: { serviceId: 's1', view: 'world' }, mentions: [{ type: 'service', id: 's1' }] })
  })

  it('names a tab after the person, else the placeholder; newest first; ten at most', () => {
    expect(tabTitle({ title: 'Mein Shop' }, 'Neuer Chat')).toBe('Mein Shop')
    expect(tabTitle({ title: null }, 'Neuer Chat')).toBe('Neuer Chat')
    expect(tabTitle({ title: '  ' }, 'Neuer Chat')).toBe('Neuer Chat')
    const a = { id: 'a', updatedAt: '2026-01-01T00:00:00Z' } as never
    const b = { id: 'b', updatedAt: '2026-01-02T00:00:00Z' } as never
    expect([a, b].sort(byRecent)).toEqual([b, a])
    expect(MAX_TABS).toBe(10)
  })

  it('talks to the conversation endpoints with the id in the path', async () => {
    reply.mockImplementation((m: string) => ok(m === 'GET' ? { items: [{ id: 'c1' }] } : { id: 'c1', title: 'x' }, m === 'POST' ? 201 : 200))
    expect(await chats.list()).toEqual([{ id: 'c1' }])
    await chats.create('Titel')
    await chats.get('c1')
    await chats.rename('c1', 'Neu')
    reply.mockImplementation(() => ok(undefined, 204))
    await chats.remove('c1')
    expect(calls.map(([m, p]) => `${m} ${p}`)).toEqual([
      'GET /assistant/conversations', 'POST /assistant/conversations', 'GET /assistant/conversations/{conversationId}',
      'PATCH /assistant/conversations/{conversationId}', 'DELETE /assistant/conversations/{conversationId}',
    ])
    expect(calls[1]![2]).toEqual({ body: { title: 'Titel' } })
    expect(calls[3]![2]).toEqual({ params: { path: { conversationId: 'c1' } }, body: { title: 'Neu' } })
  })

  it('has the tab texts in all four languages', async () => {
    for (const lang of ['de', 'en', 'fr', 'es'] as const) {
      await setLocale(lang)
      for (const k of ['assistant.tabs', 'assistant.new_chat', 'assistant.tab_new', 'assistant.tab_max', 'assistant.tab_close', 'assistant.tab_rename', 'assistant.conversation_not_found', 'assistant.conversation_limit']) {
        expect(i18n.global.te(k), `${lang} ${k}`).toBe(true)
      }
    }
    await setLocale('de')
  })
})
