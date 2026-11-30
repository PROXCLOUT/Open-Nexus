<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, useTemplateRef, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Sparkles, SendHorizontal, Square, X, ListChecks, Copy, RotateCcw, AtSign, User, Plus, Pencil } from 'lucide-vue-next'
import { errorMessage, ApiError } from '@/composables/useApi'
import { rawCall } from '@/api/client'
import { useDialogs } from '@/composables/useDialogs'
import { usePrefs } from '@/composables/usePrefs'
import { useToasts } from '@/composables/useToasts'
import { contextOfRoute } from '@/navContext'
import { streamAsk, type AskBody } from '@/composables/assistantStream'
import { implicitMention, insertMention, mentionAt, searchMentions, stillMentioned, type Mention, type MentionType } from '@/composables/assistantMentions'
import { suggestionKeys } from '@/composables/assistantSuggestions'
import { splitCitations } from '@/composables/docCitations'
import { chats, MAX_TABS, tabTitle, turnsOf, type Conversation } from '@/composables/assistantChats'
import type { S } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import IconButton from '@/components/ui/IconButton.vue'
import EvidenceList from '@/components/domain/EvidenceList.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'
import AssistantTools from './AssistantTools.vue'
import MentionPicker from './MentionPicker.vue'

/**
 * Assistant: asks with the context of the current page and the things the person pointed at with `@`, shows the answer as it arrives, then evidence,
 * model badge and a plan that runs only after confirmation. The assistant reads, it never acts.
 */
withDefaults(defineProps<{ drawer?: boolean }>(), { drawer: false })
interface Turn { id: number; question: string; mentions: Mention[]; body: AskBody; text: string; answer?: S['AssistantAnswer']; error?: string; pending: boolean; stopped?: boolean; controller?: AbortController }

const { t } = useI18n()
const route = useRoute()
const { confirmPlan } = useDialogs()
const { assistantOpen } = usePrefs()
const toasts = useToasts()

// --- chat tabs: every tab keeps its own history, draft and mentions; the server stores them per user -----------------
interface Tab { id: string; title: string | null; updatedAt: string; turns: Turn[]; loaded: boolean; draft: string; picked: Mention[] }
const LOCAL = 'local' // the tabs could not be loaded: the chat still works, it is just not kept
const tabs = ref<Tab[]>([])
const activeId = ref<string | null>(null)
const current = computed(() => tabs.value.find((x) => x.id === activeId.value) ?? null)
const turns = computed(() => current.value?.turns ?? [])
const question = ref('')
const picked = ref<Mention[]>([])
const renamingId = ref<string | null>(null)
const renameText = ref('')
const tabsBusy = ref(false)
const scroller = useTemplateRef<HTMLElement>('scroller')
const input = useTemplateRef<HTMLTextAreaElement>('input')
let seq = 0

const pageContext = computed(() => contextOfRoute(route))
const implicit = computed(() => implicitMention(pageContext.value))
const contextLabel = computed(() => {
  const c = pageContext.value
  return c && implicit.value ? t(`assistant.context_${c.type}`) : ''
})
const chips = computed(() => suggestionKeys(pageContext.value?.type))
const busy = computed(() => turns.value.some((x) => x.pending))

// --- @ mentions -----------------------------------------------------------
const caret = ref(0)
const trigger = computed(() => mentionAt(question.value, caret.value))
const pickerOpen = ref(false)
const results = ref<Mention[]>([])
const active = ref(0)
const loadingResults = ref(false)
const kind = ref<MentionType | null>(null)
let timer: ReturnType<typeof setTimeout> | undefined
let searchId = 0

watch(trigger, (tr) => {
  pickerOpen.value = tr !== null
  if (tr) schedule()
})
watch(kind, schedule)
function schedule() {
  clearTimeout(timer)
  loadingResults.value = true
  timer = setTimeout(async () => {
    const mine = ++searchId
    const query = trigger.value?.query ?? ''
    const found = await searchMentions(query, kind.value).catch(() => [])
    if (mine !== searchId) return // an older search must not overwrite a newer one
    results.value = found
    active.value = 0
    loadingResults.value = false
  }, 180)
}
onBeforeUnmount(() => { clearTimeout(timer); tabs.value.forEach((tb) => tb.turns.forEach((x) => x.controller?.abort())) })

const toTab = (c: Conversation): Tab => ({ id: c.id, title: c.title ?? null, updatedAt: c.updatedAt, turns: [], loaded: c.turnCount === 0, draft: '', picked: [] })

onMounted(async () => {
  try {
    tabs.value = (await chats.list()).map(toTab)
    if (!tabs.value.length) tabs.value = [toTab(await chats.create())]
  } catch {
    tabs.value = [{ id: LOCAL, title: null, updatedAt: new Date().toISOString(), turns: [], loaded: true, draft: '', picked: [] }]
  }
  await select(tabs.value[0]!.id)
})

async function select(id: string) {
  const old = current.value
  if (old) { old.draft = question.value; old.picked = picked.value }
  activeId.value = id
  const tab = current.value
  if (!tab) return
  question.value = tab.draft
  picked.value = tab.picked
  pickerOpen.value = false
  if (!tab.loaded) {
    tab.loaded = true
    try {
      tab.turns = turnsOf(await chats.get(tab.id)).map((x) => reactive<Turn>({ id: ++seq, question: x.question, mentions: x.mentions, body: { ...x.body, conversationId: tab.id }, text: x.text, answer: x.answer, pending: false }))
    } catch (e) {
      tab.loaded = false
      toasts.push(errorMessage(e), 'danger')
    }
  }
  await scroll()
}

async function newTab() {
  if (tabs.value.length >= MAX_TABS || tabsBusy.value) return
  tabsBusy.value = true
  try {
    const tab = toTab(await chats.create())
    tabs.value.unshift(tab)
    await select(tab.id)
    void nextTick(() => input.value?.focus())
  } catch (e) {
    toasts.push(errorMessage(e), 'danger')
  } finally { tabsBusy.value = false }
}

async function closeTab(tab: Tab) {
  tab.turns.forEach((x) => x.controller?.abort())
  if (tab.id !== LOCAL) {
    try { await chats.remove(tab.id) } catch (e) { toasts.push(errorMessage(e), 'danger'); return }
  }
  const wasActive = tab.id === activeId.value
  tabs.value = tabs.value.filter((x) => x !== tab)
  if (!tabs.value.length) { activeId.value = null; await newTab(); return }
  if (wasActive) { activeId.value = null; question.value = ''; picked.value = []; await select(tabs.value[0]!.id) }
}

function startRename(tab: Tab) {
  if (tab.id === LOCAL) return
  renamingId.value = tab.id
  renameText.value = tab.title ?? ''
}
async function commitRename() {
  const tab = tabs.value.find((x) => x.id === renamingId.value)
  const title = renameText.value.trim().slice(0, 60)
  renamingId.value = null
  if (!tab || !title || title === tab.title) return
  try { tab.title = (await chats.rename(tab.id, title)).title } catch (e) { toasts.push(errorMessage(e), 'danger') }
}

/** The tab was used: it gets its name from the first question (as the server does) and moves to the front */
function touched(tab: Tab, q: string) {
  tab.title ??= q.trim().slice(0, 40)
  tab.updatedAt = new Date().toISOString()
  tabs.value = [tab, ...tabs.value.filter((x) => x !== tab)]
}

function pick(m: Mention) {
  const tr = trigger.value
  if (!tr) return
  const next = insertMention(question.value, tr, m.label)
  question.value = next.text
  if (!picked.value.some((p) => p.type === m.type && p.id === m.id)) picked.value = [...picked.value, m]
  pickerOpen.value = false
  void nextTick(() => {
    input.value?.focus()
    input.value?.setSelectionRange(next.caret, next.caret)
    caret.value = next.caret
  })
}
function removeMention(m: Mention) {
  picked.value = picked.value.filter((p) => p !== m)
  question.value = question.value.replace(`@${m.label.replace(/\s+/g, '_')}`, '').replace(/ {2,}/g, ' ')
}
function startMention() {
  const el = input.value
  const pos = el?.selectionStart ?? question.value.length
  const lead = pos > 0 && !/\s/.test(question.value[pos - 1]!) ? ' ' : ''
  question.value = `${question.value.slice(0, pos)}${lead}@${question.value.slice(pos)}`
  const next = pos + lead.length + 1
  void nextTick(() => { el?.focus(); el?.setSelectionRange(next, next); caret.value = next })
}
function syncCaret() { caret.value = input.value?.selectionStart ?? question.value.length }

function onKey(e: KeyboardEvent) {
  if (e.isComposing) return
  if (pickerOpen.value) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault()
      const n = results.value.length
      if (n) active.value = (active.value + (e.key === 'ArrowDown' ? 1 : n - 1)) % n
      return
    }
    if ((e.key === 'Enter' || e.key === 'Tab') && !e.shiftKey && results.value[active.value]) {
      e.preventDefault()
      pick(results.value[active.value]!)
      return
    }
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); pickerOpen.value = false; return }
  }
  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); void ask() }
}
function onEsc() { if (!pickerOpen.value) assistantOpen.value = false }

// --- asking -----------------------------------------------------------------
function bodyFor(q: string): AskBody {
  const mentions: AskBody['mentions'] = []
  const imp = implicit.value
  if (imp?.mention) mentions.push(imp.mention)
  for (const m of stillMentioned(q, picked.value)) mentions.push({ type: m.type, id: m.id, label: m.label })
  return { question: q, ...(current.value && current.value.id !== LOCAL ? { conversationId: current.value.id } : {}), ...(imp?.scope ? { context: imp.scope } : {}), ...(mentions.length ? { mentions } : {}) }
}

async function ask(text?: string) {
  const q = (text ?? question.value).trim()
  if (!q || busy.value) return
  const mentions = text ? [] : stillMentioned(q, picked.value)
  const tab = current.value
  if (!tab) return
  const turn = reactive<Turn>({ id: ++seq, question: q, mentions, body: bodyFor(q), text: '', pending: true })
  tab.turns.push(turn)
  if (!text) { question.value = ''; picked.value = []; pickerOpen.value = false }
  await run(turn)
  if (turn.answer) touched(tab, q)
}

async function run(turn: Turn) {
  turn.text = ''; turn.error = undefined; turn.answer = undefined; turn.stopped = false; turn.pending = true
  turn.controller = new AbortController()
  await scroll()
  try {
    const answer = await streamAsk(turn.body, { signal: turn.controller.signal, onDelta: (d) => { turn.text += d; void scroll() } })
    turn.answer = answer
    turn.text = answer.answer // the final text replaces the streamed one (the server cleaned it)
  } catch (e) {
    if (turn.controller.signal.aborted) turn.stopped = true
    else turn.error = e instanceof ApiError || e instanceof Error ? errorMessage(e) : t('error.network')
  } finally {
    turn.pending = false
    turn.controller = undefined
    await scroll()
  }
}
function stop(turn: Turn) { turn.controller?.abort() }
function retry(turn: Turn) { void run(turn) }

async function copy(turn: Turn) {
  try {
    await navigator.clipboard.writeText(turn.text)
    toasts.push(t('common.copied'), 'ok')
  } catch { toasts.push(t('assistant.copy_failed'), 'danger') }
}

async function scroll() {
  await nextTick()
  scroller.value?.scrollTo({ top: scroller.value.scrollHeight })
}

function review(plan: S['AssistantPlan']) {
  confirmPlan({
    title: t('assistant.plan_title'),
    initialPlan: plan,
    // The call comes from the server's proposal; it runs with the user's own rights only after "confirm".
    request: (confirm) => rawCall(plan.call.method, plan.call.path, { ...(plan.call.body ?? {}), confirm }),
  })
}

defineExpose({ ask, turns })
</script>

<template>
  <section class="asst" :aria-label="t('assistant.title')" @keydown.esc="onEsc">
    <header class="head">
      <h2 v-if="!drawer"><Sparkles :size="18" aria-hidden="true" /> {{ t('assistant.title') }}</h2>
      <AssistantTools :on-service="pageContext?.type === 'service'" />
      <IconButton v-if="!drawer" class="close" :icon="X" :label="t('common.close')" @click="assistantOpen = false" />
    </header>

    <div class="tabs" role="tablist" :aria-label="t('assistant.tabs')">
      <div v-for="tab in tabs" :key="tab.id" class="tab" :class="{ on: tab.id === activeId }">
        <input
          v-if="renamingId === tab.id" v-model="renameText" class="control rename" maxlength="60" :aria-label="t('assistant.tab_rename')"
          @keydown.enter.prevent="commitRename" @keydown.esc.stop.prevent="renamingId = null" @blur="commitRename"
        />
        <button v-else type="button" role="tab" class="name" :aria-selected="tab.id === activeId" :title="tabTitle(tab, t('assistant.new_chat'))" @click="select(tab.id)" @dblclick="startRename(tab)">{{ tabTitle(tab, t('assistant.new_chat')) }}</button>
        <button v-if="tab.id === activeId && renamingId !== tab.id && tab.id !== 'local'" type="button" class="mini" :aria-label="t('assistant.tab_rename')" @click="startRename(tab)"><Pencil :size="12" aria-hidden="true" /></button>
        <button type="button" class="mini" :aria-label="t('assistant.tab_close', { name: tabTitle(tab, t('assistant.new_chat')) })" @click="closeTab(tab)"><X :size="12" aria-hidden="true" /></button>
      </div>
      <IconButton class="plus" :icon="Plus" :label="tabs.length >= MAX_TABS ? t('assistant.tab_max', { n: MAX_TABS }) : t('assistant.tab_new')" :disabled="tabs.length >= MAX_TABS || tabsBusy" @click="newTab" />
    </div>

    <div ref="scroller" class="log" aria-live="polite">
      <div v-if="!turns.length" class="intro">
        <p class="muted">{{ t('assistant.intro') }}</p>
        <p class="small faint">{{ t('assistant.never_acts') }}</p>
      </div>
      <article v-for="turn in turns" :key="turn.id" class="turn">
        <div class="msg me">
          <p class="bubble">{{ turn.question }}</p>
          <ul v-if="turn.mentions.length" class="plain refs" :aria-label="t('assistant.mentions')">
            <li v-for="m in turn.mentions" :key="m.type + m.id" class="ref">@{{ m.label }}</li>
          </ul>
        </div>
        <div class="msg bot">
          <span class="avatar" aria-hidden="true"><Sparkles :size="14" /></span>
          <div class="body">
            <p v-if="turn.pending && !turn.text" class="muted thinking" role="status">{{ t('assistant.thinking') }} <span class="small faint">{{ t('assistant.thinking_hint') }}</span></p>
            <p v-if="turn.text" class="bubble txt" :class="{ live: turn.pending }"><template v-for="(part, i) in splitCitations(turn.text)" :key="i"><RouterLink v-if="'href' in part" class="cite" :to="part.href">{{ part.label }}</RouterLink><template v-else>{{ part.text }}</template></template></p>
            <p v-if="turn.stopped" class="small faint">{{ t('assistant.stopped') }}</p>
            <div v-if="turn.error" class="err" role="alert">
              <p>{{ turn.error }}</p>
              <Button size="s" :icon="RotateCcw" @click="retry(turn)">{{ t('assistant.retry') }}</Button>
            </div>
            <template v-if="turn.answer">
              <details v-if="turn.answer.evidence.length" class="evidence">
                <summary>{{ t('assistant.evidence_n', { n: turn.answer.evidence.length }) }}</summary>
                <EvidenceList :items="turn.answer.evidence" :label="t('assistant.evidence')" />
              </details>
              <div v-if="turn.answer.plan" class="plan">
                <p class="small"><ListChecks :size="14" aria-hidden="true" /> {{ t('assistant.plan_proposed') }}</p>
                <Button size="s" variant="primary" @click="review(turn.answer.plan)">{{ t('assistant.review_plan') }}</Button>
              </div>
            </template>
            <div v-if="turn.answer || turn.text && !turn.pending" class="foot">
              <LocationBadge v-if="turn.answer" :location="turn.answer.model.location" :provider="turn.answer.model.displayName" compact />
              <span v-if="turn.answer" class="small faint">{{ turn.answer.model.displayName }}</span>
              <IconButton :icon="Copy" :label="t('common.copy')" @click="copy(turn)" />
            </div>
            <Button v-if="turn.pending" size="s" :icon="Square" class="stop" @click="stop(turn)">{{ t('assistant.stop') }}</Button>
          </div>
        </div>
      </article>
    </div>

    <form class="ask" @submit.prevent="ask()">
      <div v-if="pickerOpen" class="pickwrap"><MentionPicker :items="results" :active="active" :loading="loadingResults" :filter="kind" @pick="pick" @filter="kind = $event" /></div>
      <ul class="plain chips" :aria-label="t('assistant.suggestions')">
        <li v-for="k in chips" :key="k"><button type="button" class="chip" :disabled="busy" @click="ask(t(`assistant.sugg.${k}`))">{{ t(`assistant.sugg.${k}`) }}</button></li>
      </ul>
      <p v-if="contextLabel" class="ctx small faint"><User :size="12" aria-hidden="true" /> {{ t('assistant.context', { what: contextLabel }) }}</p>
      <ul v-if="picked.length" class="plain refs" :aria-label="t('assistant.mentions')">
        <li v-for="m in picked" :key="m.type + m.id" class="ref">
          @{{ m.label }}
          <button type="button" class="x" :aria-label="t('assistant.remove_mention', { name: m.label })" @click="removeMention(m)"><X :size="12" aria-hidden="true" /></button>
        </li>
      </ul>
      <label class="sr-only" for="asst-q">{{ t('assistant.placeholder') }}</label>
      <div class="field">
        <textarea
          id="asst-q" ref="input" v-model="question" class="control" rows="2" :placeholder="t('assistant.placeholder')"
          role="combobox" aria-autocomplete="list" :aria-expanded="pickerOpen" aria-controls="asst-mentions" :aria-activedescendant="pickerOpen ? `asst-mention-${active}` : undefined"
          @keydown="onKey" @keyup="syncCaret" @click="syncCaret" @input="syncCaret"
        />
        <div class="side">
          <IconButton :icon="AtSign" :label="t('assistant.mention_title', { at: '@' })" @click="startMention" />
          <Button v-if="busy" type="button" variant="primary" safe :icon="Square" :aria-label="t('assistant.stop')" @click="stop(turns[turns.length - 1]!)" />
          <Button v-else type="submit" variant="primary" safe :icon="SendHorizontal" :aria-label="t('assistant.ask')" :disabled="!question.trim()" />
        </div>
      </div>
      <p class="small faint keys">{{ t('assistant.keys', { at: '@' }) }}</p>
    </form>
  </section>
</template>

<style scoped>
.asst { display: flex; flex-direction: column; height: 100%; min-height: 0; }
.head { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-2); padding: var(--sp-2) var(--sp-3) var(--sp-2) var(--sp-4); border-bottom: 1px solid var(--border); }
.head h2 { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs); margin-right: auto; }
.close { margin-left: auto; }
.tabs { display: flex; align-items: center; gap: var(--sp-1); overflow-x: auto; padding: var(--sp-1) var(--sp-3); border-bottom: 1px solid var(--border); scrollbar-width: thin; }
.tab { display: inline-flex; align-items: center; flex: none; max-width: 11rem; border: 1px solid var(--border); border-radius: var(--radius); background: transparent; }
.tab.on { background: var(--accent-soft); border-color: var(--accent); }
.name { font: inherit; font-size: 0.85rem; color: var(--text-2); background: transparent; border: 0; padding: 0.2rem 0.5rem; min-height: 1.8rem; cursor: pointer; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 8rem; }
.tab.on .name { color: var(--text); }
.mini { display: inline-grid; place-items: center; border: 0; background: transparent; color: var(--text-3); cursor: pointer; padding: 0.25rem; min-height: 1.8rem; }
.mini:hover { color: var(--text); }
.rename { width: 8rem; padding: 0.15rem 0.4rem; font-size: 0.85rem; }
.plus { flex: none; }
.log { flex: 1; overflow: auto; padding: var(--sp-4); display: grid; gap: var(--sp-5); align-content: start; }
.turn { display: grid; gap: var(--sp-3); }
.msg { display: flex; gap: var(--sp-2); min-width: 0; }
.msg.me { flex-direction: column; align-items: flex-end; gap: var(--sp-1); }
.bubble { margin: 0; padding: var(--sp-2) var(--sp-3); border-radius: var(--radius); overflow-wrap: anywhere; }
.me .bubble { max-width: 90%; background: var(--accent-soft); border-radius: var(--radius) var(--radius) 2px var(--radius); }
.bot .bubble { background: var(--surface-2); border: 1px solid var(--border); border-radius: 2px var(--radius) var(--radius) var(--radius); }
.avatar { flex: none; display: grid; place-items: center; width: 1.6rem; height: 1.6rem; border-radius: 50%; border: 1px solid var(--border); color: var(--accent); margin-top: 2px; }
.body { display: grid; gap: var(--sp-2); min-width: 0; flex: 1; justify-items: start; }
.txt { white-space: pre-wrap; max-width: 100%; }
.txt.live::after { content: ''; display: inline-block; width: 0.5ch; height: 1em; margin-left: 2px; vertical-align: text-bottom; background: var(--accent); animation: blink 1s steps(2, start) infinite; }
@keyframes blink { to { visibility: hidden; } }
@media (prefers-reduced-motion: reduce) { .txt.live::after { animation: none; } }
.thinking { margin: 0; }
.cite { color: var(--accent); text-decoration: underline; text-underline-offset: 2px; }
.err { border: 1px solid color-mix(in srgb, var(--danger, #d44) 45%, transparent); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); display: grid; gap: var(--sp-2); justify-items: start; max-width: 100%; }
.err p { margin: 0; overflow-wrap: anywhere; }
.evidence { width: 100%; font-size: 0.9rem; }
.evidence summary { cursor: pointer; color: var(--text-2); padding: 2px 0; }
.plan { display: flex; align-items: center; gap: var(--sp-3); flex-wrap: wrap; border: 1px dashed var(--border-strong); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); }
.plan p { margin: 0; display: flex; gap: var(--sp-1); align-items: center; }
.foot { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.refs { display: flex; gap: var(--sp-1); flex-wrap: wrap; }
.ref { display: inline-flex; align-items: center; gap: 4px; font-size: 0.8rem; color: var(--accent); background: var(--accent-soft); border-radius: 999px; padding: 0.1rem 0.55rem; }
.x { display: inline-grid; place-items: center; border: 0; background: transparent; color: inherit; cursor: pointer; padding: 0; }
.ask { position: relative; display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border-top: 1px solid var(--border); }
.chips { display: flex; gap: var(--sp-2); overflow-x: auto; padding-bottom: 2px; scrollbar-width: thin; }
.chip { font: inherit; font-size: 0.85rem; white-space: nowrap; color: var(--text-2); background: transparent; border: 1px solid var(--border-strong); border-radius: 999px; padding: 0.25rem 0.75rem; min-height: 1.9rem; cursor: pointer; }
.chip:hover:not(:disabled) { color: var(--accent); border-color: var(--accent); }
.chip:disabled { opacity: 0.5; cursor: not-allowed; }
.ctx { margin: 0; display: flex; align-items: center; gap: var(--sp-1); }
.field { display: grid; grid-template-columns: 1fr auto; gap: var(--sp-2); align-items: end; }
.field textarea { resize: none; field-sizing: content; max-height: 8rem; }
.side { display: flex; gap: var(--sp-1); align-items: center; }
.keys { margin: 0; }

.pickwrap { position: absolute; left: var(--sp-4); right: var(--sp-4); bottom: calc(100% - 2px); z-index: 10; }
@media (max-width: 640px) {
  .log { padding: var(--sp-3); }
  .field textarea { font-size: 16px; } /* no zoom-in on iOS */
  .keys { display: none; }
}
</style>
