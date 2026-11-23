<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Activity, Cloud, CircleAlert, Cpu, Info, ListChecks, Send, Sparkles, TriangleAlert, X } from 'lucide-vue-next'
import { ApiError, api, errorMessage, unwrap } from '@/composables/useApi'
import { rawCall } from '@/api/client'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { useWorld } from '@/composables/useWorld'
import Button from '@/components/ui/Button.vue'
import { demoAnswer, demoReport } from './data/demo'
import type { S } from '@/api/types'

/**
 * AI situation report + "Frag die Lage". The assistant never acts: suggested plans open the plan dialog (confirm required).
 * Evidence chips jump to the referenced target/origin on the map.
 */
const emit = defineEmits<{ close: [] }>()
const w = useWorld()
const { t, locale } = useI18n()
const { confirmPlan } = useDialogs()
const toasts = useToasts()

const report = w.report
const busy = ref(false)
const error = ref('')
const question = ref('')
const asking = ref(false)
const answer = ref<S['AssistantAnswer']>()
const askError = ref('')

const fallback = (e: unknown) => w.demoOn.value && (!(e instanceof ApiError) || [501, 404, 403].includes(e.problem.status))

function focusBody() {
  const s = w.selection.value
  if (!s) return null
  if (s.type === 'origin') return { type: 'origin' as const, id: s.id }
  if (s.type === 'server') return { type: 'node' as const, id: s.id.replace(/^server:/, '') }
  const [ty, ...rest] = s.id.split(':')
  return ty === 'domain' || ty === 'service' ? { type: ty, id: rest.join(':') } : null
}

async function create(refresh = false) {
  busy.value = true
  error.value = ''
  try {
    report.value = await unwrap(api.POST('/security/situation-report', { body: { range: w.filters.range, focus: focusBody() as never, refresh } }))
  } catch (e) {
    if (fallback(e) && w.map.value) report.value = demoReport(w.demoTopo.value, w.map.value, w.filters.range)
    else error.value = e instanceof ApiError && e.problem.status === 501 ? t('cc.pending.title') : errorMessage(e)
  } finally { busy.value = false }
}

async function ask() {
  const q = question.value.trim()
  if (!q) return
  asking.value = true
  askError.value = ''
  answer.value = undefined
  try {
    answer.value = await unwrap(api.POST('/assistant/ask', { body: { question: q, context: { view: 'world', filters: { range: w.filters.range, nodeId: w.filters.serverId ? w.filters.serverId.replace(/^server:/, '') : null, kinds: w.filters.kinds, focus: focusBody() } } } as never }))
  } catch (e) {
    if (fallback(e)) answer.value = demoAnswer(q)
    else askError.value = errorMessage(e)
  } finally { asking.value = false }
}

function review(plan: S['AssistantPlan']) {
  confirmPlan({
    title: t('assistant.plan_title'),
    initialPlan: plan,
    // The call comes from the model's proposal; it runs with the person's own rights only after "confirm".
    request: (confirm) => rawCall(plan.call.method, plan.call.path, { ...(plan.call.body ?? {}), confirm }),
  })
}
function jump(ref_: string) { if (!w.focusRef(ref_)) toasts.push(t('cc.ai.not_found'), 'info') }
function jumpTarget(x: { type: string; id: string }) { if (!w.focusTarget(x.type, x.id)) toasts.push(t('cc.ai.not_found'), 'info') }
const sevIcon = (s: string) => (s === 'critical' ? CircleAlert : s === 'warning' ? TriangleAlert : Info)
const modelIcon = (loc: string) => (loc === 'local' ? Cpu : Cloud)
const time = computed(() => (report.value ? new Date(report.value.generatedAt).toLocaleTimeString(locale.value) : ''))
</script>

<template>
  <aside class="ai" :aria-label="t('cc.ai.title')">
    <header>
      <h2><Sparkles :size="16" aria-hidden="true" />{{ t('cc.ai.title') }}</h2>
      <button type="button" class="x" :aria-label="t('world.detail.close')" @click="emit('close')"><X :size="18" aria-hidden="true" /></button>
    </header>

    <div class="body">
      <p v-if="w.demoOn.value" class="demo">{{ t('cc.ai.demo_note') }}</p>
      <Button variant="primary" :busy="busy" :icon="Activity" @click="create(!!report)">{{ report ? t('cc.ai.refresh') : t('cc.ai.create') }}</Button>
      <p v-if="error" class="err" role="alert">{{ error }}</p>

      <article v-if="report" class="rep">
        <div class="meta">
          <span class="badge" :class="report.model.location" :title="t(`cc.ai.loc_hint.${report.model.location}`)"><component :is="modelIcon(report.model.location)" :size="13" aria-hidden="true" />{{ t(`cc.ai.loc.${report.model.location}`) }} · {{ report.model.displayName ?? report.model.id }}</span>
          <span class="cc-muted small">{{ t('cc.ai.confidence', { level: t(`cc.ai.conf.${report.confidence}`) }) }} · {{ time }}<template v-if="report.cached"> · {{ t('cc.ai.cached') }}</template></span>
        </div>
        <p v-if="report.dataNote" class="small cc-muted">{{ t(`cc.ai.data.${report.dataNote}`) }}</p>
        <p class="sum">{{ report.summary }}</p>
        <section v-for="(h, i) in report.highlights" :key="i" class="hl" :class="`sev-${h.severity}`">
          <h3><component :is="sevIcon(h.severity)" :size="14" aria-hidden="true" />{{ h.title }}<span class="sr"> ({{ t(`cc.feed.sev.${h.severity}`) }})</span></h3>
          <p>{{ h.explanation }}</p>
          <div class="chips">
            <button v-for="(e, j) in h.evidence" :key="`e${j}`" type="button" class="chip" :title="t('cc.ai.jump')" @click="jump(e.ref)"><span class="k">{{ t(`cc.ai.ev.${e.kind}`) }}</span>{{ e.text }}</button>
            <button v-for="(x, j) in h.targets ?? []" :key="`t${j}`" type="button" class="chip tgt" :title="t('cc.ai.jump')" @click="jumpTarget(x)">{{ t('cc.ai.ev.target') }}: {{ w.topoById.value.get(`${x.type === 'node' ? 'server' : x.type}:${x.id}`)?.label ?? x.id }}</button>
          </div>
          <div v-if="h.suggestedPlan" class="plan">
            <span class="small"><ListChecks :size="14" aria-hidden="true" /> {{ t('assistant.plan_proposed') }}</span>
            <Button size="s" variant="secondary" @click="review(h.suggestedPlan as S['AssistantPlan'])">{{ t('assistant.review_plan') }}</Button>
          </div>
        </section>
      </article>

      <section class="ask">
        <h3>{{ t('cc.ai.ask_title') }}</h3>
        <form @submit.prevent="ask">
          <input v-model="question" type="text" maxlength="500" :placeholder="t('cc.ai.ask_ph')" :aria-label="t('cc.ai.ask_title')" />
          <Button type="submit" variant="secondary" size="s" :busy="asking" :icon="Send" :disabled="!question.trim()">{{ t('cc.ai.ask_go') }}</Button>
        </form>
        <p v-if="askError" class="err" role="alert">{{ askError }}</p>
        <article v-if="answer" class="ans">
          <span class="badge" :class="answer.model.location"><component :is="modelIcon(answer.model.location)" :size="13" aria-hidden="true" />{{ t(`cc.ai.loc.${answer.model.location}`) }} · {{ answer.model.displayName }}</span>
          <p>{{ answer.answer }}</p>
          <div v-if="answer.plan" class="plan"><span class="small"><ListChecks :size="14" aria-hidden="true" /> {{ t('assistant.plan_proposed') }}</span><Button size="s" variant="secondary" @click="review(answer.plan as S['AssistantPlan'])">{{ t('assistant.review_plan') }}</Button></div>
        </article>
      </section>
    </div>
  </aside>
</template>

<style scoped>
.ai { width: 25rem; max-width: 100%; max-height: 100%; display: flex; flex-direction: column; background: color-mix(in srgb, var(--surface) 90%, transparent); border: 1px solid var(--border-strong); border-radius: var(--radius-l); box-shadow: var(--shadow-2), var(--hl); overflow: hidden; }
header { display: flex; justify-content: space-between; align-items: center; padding: var(--sp-2) var(--sp-3); border-bottom: 1px solid var(--border); }
h2 { margin: 0; display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs-xs); letter-spacing: 0.1em; text-transform: uppercase; color: var(--accent); }
.x { width: var(--touch); height: var(--touch); display: grid; place-items: center; border: 0; background: none; color: var(--text); cursor: pointer; border-radius: var(--radius); }
.x:hover { background: var(--accent-soft); } .x:focus-visible, .chip:focus-visible, input:focus-visible { outline: 2px solid var(--focus); outline-offset: 1px; }
.body { padding: var(--sp-3); display: grid; gap: var(--sp-3); overflow: auto; align-content: start; scrollbar-width: thin; }
.demo { margin: 0; padding: var(--sp-2); border: 1px dashed var(--warn); border-radius: var(--radius); color: var(--warn); font-size: var(--fs-xs); }
.err { color: var(--danger); margin: 0; font-size: var(--fs-s); }
.meta { display: grid; gap: 2px; }
.badge { display: inline-flex; width: fit-content; align-items: center; gap: 6px; padding: 2px 10px; border: 1px solid var(--border-strong); border-radius: 999px; font-size: var(--fs-xs); font-weight: 600; }
.badge.local { color: var(--ok); border-color: var(--ok); } .badge.external { color: var(--warn); border-color: var(--warn); }
.small { font-size: var(--fs-xs); margin: 0; } .cc-muted { color: var(--text-2); }
.sum { margin: 0; font-size: var(--fs); line-height: 1.5; }
.hl { border-left: 3px solid var(--accent); padding: var(--sp-2) var(--sp-3); background: var(--surface-2); border-radius: 0 var(--radius) var(--radius) 0; display: grid; gap: var(--sp-2); }
.hl.sev-warning { border-left-color: var(--warn); } .hl.sev-critical { border-left-color: var(--danger); }
.hl h3 { margin: 0; display: flex; gap: 6px; align-items: center; font-size: var(--fs-s); }
.hl p { margin: 0; font-size: var(--fs-s); color: var(--text-2); }
.chips { display: flex; flex-wrap: wrap; gap: var(--sp-1); }
.chip { min-height: 2rem; padding: 0 var(--sp-2); border: 1px solid var(--border-strong); border-radius: 999px; background: none; color: var(--text); font: inherit; font-size: var(--fs-xs); cursor: pointer; text-align: left; }
.chip:hover { border-color: var(--accent); background: var(--accent-soft); }
.chip .k { color: var(--accent); margin-right: 6px; font-weight: 650; }
.plan { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-2); border: 1px dashed var(--border-strong); border-radius: var(--radius); padding: var(--sp-1) var(--sp-2); }
.plan span { display: flex; gap: 4px; align-items: center; }
.ask h3 { margin: 0 0 var(--sp-2); font-size: var(--fs-xs); letter-spacing: 0.08em; text-transform: uppercase; color: var(--text-2); }
.ask form { display: grid; grid-template-columns: 1fr auto; gap: var(--sp-2); }
input { min-height: var(--control-h); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface-2); color: var(--text); padding: 0 var(--sp-3); font: inherit; font-size: var(--fs-s); min-width: 0; }
.ans { margin-top: var(--sp-2); display: grid; gap: var(--sp-2); font-size: var(--fs-s); }
.ans p { margin: 0; }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }
</style>
