import { api, unwrap } from '@/composables/useApi'
import type { S } from '@/api/types'
import type { AskBody } from '@/composables/assistantStream'
import type { Mention } from '@/composables/assistantMentions'

/**
 * The chat tabs of the assistant (`/assistant/conversations`): kept on the server per user, so they survive a reload and a device change.
 * The server appends question and answer itself when a question carries `conversationId`; the panel only lists, opens, renames and closes.
 */
export type Conversation = S['AssistantConversation']
export type ConversationFull = S['AssistantConversationFull']
/** Open tabs at most (the server enforces the same number: `409 assistant.conversation_limit`) */
export const MAX_TABS = 10

export const chats = {
  list: () => unwrap(api.GET('/assistant/conversations')).then((r) => r.items),
  create: (title?: string) => unwrap(api.POST('/assistant/conversations', { body: title ? { title } : {} })),
  get: (id: string) => unwrap(api.GET('/assistant/conversations/{conversationId}', { params: { path: { conversationId: id } } })),
  rename: (id: string, title: string) => unwrap(api.PATCH('/assistant/conversations/{conversationId}', { params: { path: { conversationId: id } }, body: { title } })),
  remove: (id: string) => unwrap(api.DELETE('/assistant/conversations/{conversationId}', { params: { path: { conversationId: id } } })),
}

/** A turn as the panel shows it, rebuilt from the stored one: the context and the mentions of that question stay with it (retry asks the same thing). */
export interface StoredTurn { question: string; mentions: Mention[]; body: AskBody; text: string; answer: S['AssistantAnswer'] }

export function turnsOf(c: ConversationFull): StoredTurn[] {
  return c.turns.map((t) => {
    const ctx = t.context as { serviceId?: string; subscriptionId?: string; view?: 'world' }
    const context = Object.fromEntries(Object.entries(ctx).filter(([k, v]) => ['serviceId', 'subscriptionId', 'view'].includes(k) && typeof v === 'string')) as NonNullable<AskBody['context']>
    return {
      question: t.question,
      mentions: t.mentions.map((m) => ({ type: m.type, id: m.id, label: m.label ?? m.id })),
      body: { question: t.question, ...(Object.keys(context).length ? { context } : {}), ...(t.mentions.length ? { mentions: t.mentions.map((m) => ({ type: m.type, id: m.id })) } : {}) },
      text: t.answer.answer,
      answer: t.answer,
    }
  })
}

/** The name shown on a tab: the person's, else the first question, else a placeholder */
export const tabTitle = (c: Pick<Conversation, 'title'>, fallback: string): string => (c.title?.trim() ? c.title : fallback)

/** Newest first; a tab that was just opened or used moves to the front */
export const byRecent = (a: Conversation, b: Conversation): number => Date.parse(b.updatedAt) - Date.parse(a.updatedAt)
