import { api, unwrap } from '@/composables/useApi'
import type { ContextType } from '@/navContext'

export type MentionType = 'project' | 'environment' | 'service' | 'database' | 'domain'
export const MENTION_TYPES: readonly MentionType[] = ['project', 'environment', 'service', 'database', 'domain']
export interface Mention { type: MentionType; id: string; label: string; hint?: string }

/** The `@word` the caret is in: `@` must start the text or follow whitespace, the word has no whitespace. */
export function mentionAt(text: string, caret: number): { start: number; query: string } | null {
  const before = text.slice(0, caret)
  const at = before.lastIndexOf('@')
  if (at < 0 || (at > 0 && !/\s/.test(before[at - 1]!))) return null
  const query = before.slice(at + 1)
  return /\s/.test(query) ? null : { start: at, query }
}

/** Replaces the `@word` by the mention's name (the chip carries the id) and returns the new text with the caret behind it. */
export function insertMention(text: string, trigger: { start: number; query: string }, label: string): { text: string; caret: number } {
  const end = trigger.start + 1 + trigger.query.length
  const insert = `@${label.replace(/\s+/g, '_')} `
  return { text: text.slice(0, trigger.start) + insert + text.slice(end), caret: trigger.start + insert.length }
}

/** Mentions that are no longer in the text are dropped (the person deleted the `@name`). */
export function stillMentioned(text: string, mentions: Mention[]): Mention[] {
  return mentions.filter((m) => text.includes(`@${m.label.replace(/\s+/g, '_')}`))
}

/** What the page the person is on already tells the assistant (without an `@`). */
export function implicitMention(ctx: { type: ContextType; id: string } | null): AssistantImplicit | null {
  if (!ctx) return null
  if (ctx.type === 'project' || ctx.type === 'environment' || ctx.type === 'domain') return { mention: { type: ctx.type, id: ctx.id } }
  if (ctx.type === 'service') return { scope: { serviceId: ctx.id } }
  if (ctx.type === 'subscription') return { scope: { subscriptionId: ctx.id } }
  return null
}
export interface AssistantImplicit { mention?: { type: MentionType; id: string }; scope?: { serviceId?: string; subscriptionId?: string } }

const LIMIT = 6

/** Searches what the person may see with the existing list endpoints (the server filters by rights); `type` null = all kinds. */
export async function searchMentions(query: string, type: MentionType | null = null): Promise<Mention[]> {
  const q = query.trim() || undefined
  const want = (t: MentionType) => type === null || type === t
  const out: Promise<Mention[]>[] = []
  if (want('project') || want('environment')) {
    const projects = unwrap(api.GET('/projects', { params: { query: { q, perPage: want('project') ? LIMIT : 3 } } })).then((p) => p.items)
    if (want('project')) out.push(projects.then((items) => items.map((p) => ({ type: 'project' as const, id: p.id, label: p.name }))))
    if (want('environment')) {
      out.push(projects.then(async (items) => {
        const lists = await Promise.all(items.slice(0, 3).map((p) => unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: p.id }, query: { perPage: LIMIT } } })).then((e) => e.items.map((env) => ({ type: 'environment' as const, id: env.id, label: env.name, hint: p.name }))).catch(() => [])))
        const all = lists.flat()
        return (q ? all.filter((e) => e.label.toLowerCase().includes(q.toLowerCase()) || (e.hint ?? '').toLowerCase().includes(q.toLowerCase())) : all).slice(0, LIMIT)
      }))
    }
  }
  if (want('service') || want('database')) {
    out.push(unwrap(api.GET('/services', { params: { query: { q, perPage: LIMIT, ...(type === 'database' ? { kind: 'database' as const } : {}) } } })).then((r) => r.items
      .filter((s) => type === null || (type === 'database') === (s.kind === 'database'))
      .map((s) => ({ type: (s.kind === 'database' ? 'database' : 'service') as MentionType, id: s.id, label: s.name }))))
  }
  if (want('domain')) out.push(unwrap(api.GET('/domains', { params: { query: { q, perPage: LIMIT } } })).then((r) => r.items.map((d) => ({ type: 'domain' as const, id: d.id, label: d.hostname }))))
  const settled = await Promise.allSettled(out)
  return settled.flatMap((r) => (r.status === 'fulfilled' ? r.value : []))
}
