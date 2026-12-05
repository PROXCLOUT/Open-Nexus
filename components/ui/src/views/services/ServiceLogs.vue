<script setup lang="ts">
import { nextTick, onUnmounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Sparkles, RefreshCw, Pause, Play, ShieldAlert } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { rawCall } from '@/api/client'
import LoadState from '@/components/domain/LoadState.vue'
import EvidenceList from '@/components/domain/EvidenceList.vue'
import LocationBadge from '@/components/domain/LocationBadge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { LogLine, S, Service } from '@/api/types'
import { ansiSegments } from '@/utils/ansi'
import { isImageService } from './workload'

const props = defineProps<{ service: Service }>()
const { t, te, d } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()

const lines = ref<LogLine[]>([])
const count = ref('200')
const follow = ref(false)
const loading = ref(true)
const error = ref('')
const truncated = ref(false)
const box = useTemplateRef<HTMLElement>('box')
let timer: ReturnType<typeof setInterval> | undefined

async function load() {
  try {
    const res = await unwrap(api.GET('/services/{serviceId}/logs', { params: { path: { serviceId: props.service.id }, query: { lines: Number(count.value) } } }))
    lines.value = res.items.map((l) => (l.text === 'service.no_workload' ? { ...l, text: t('service.no_workload') } : l))
    truncated.value = !!res.truncated
    error.value = ''
    if (follow.value) { await nextTick(); box.value?.scrollTo({ top: box.value.scrollHeight }) }
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
void load()
watch(count, load)
watch(follow, (on) => {
  clearInterval(timer)
  if (on) timer = setInterval(() => { if (document.visibilityState !== 'hidden') void load() }, 3000)
})
onUnmounted(() => clearInterval(timer))

// AI assessment
const diagnosing = ref(false)
const diagError = ref('')
const diagnosis = ref<S['Diagnosis']>()
async function diagnose() {
  diagnosing.value = true
  diagError.value = ''
  try {
    diagnosis.value = await unwrap(api.POST('/services/{serviceId}/diagnose', { params: { path: { serviceId: props.service.id } }, body: { lines: Number(count.value) } }))
  } catch (e) { diagError.value = errorMessage(e) } finally { diagnosing.value = false }
}
function findingTitle(f: S['Finding']) {
  if (f.titleKey && te(f.titleKey)) return t(f.titleKey, f.params ?? {})
  return f.title ?? f.titleKey ?? ''
}
function review(plan: S['AssistantPlan']) {
  confirmPlan({ title: t('assistant.plan_title'), initialPlan: plan, request: (confirm) => rawCall(plan.call.method, plan.call.path, { ...(plan.call.body ?? {}), confirm }) })
}
const tone = { info: 'info', warning: 'warn', critical: 'danger' } as const
</script>

<template>
  <div class="stack">
    <div class="row between">
      <div class="row">
        <SelectField v-model="count" :label="t('logs.lines')" :options="['100', '200', '500', '1000'].map((v) => ({ value: v, label: v }))" />
        <Switch v-model="follow" :label="t('logs.follow')" />
      </div>
      <div class="row">
        <Button :icon="RefreshCw" @click="load">{{ t('common.refresh') }}</Button>
        <Button v-if="can('ai.use')" variant="primary" :icon="Sparkles" :busy="diagnosing" @click="diagnose">{{ t('logs.diagnose') }}</Button>
      </div>
    </div>

    <p v-if="diagError" class="err" role="alert">{{ diagError }}</p>
    <Card v-if="diagnosis" :title="t('logs.assessment')">
      <div class="stack">
        <p class="ans">{{ diagnosis.answer }}</p>
        <div class="row">
          <Badge>{{ diagnosis.model.displayName }}</Badge><LocationBadge :location="diagnosis.model.location" :provider="diagnosis.model.displayName" />
        </div>
        <ul class="plain stack">
          <li v-for="(f, i) in diagnosis.findings" :key="i" class="finding">
            <div class="row"><Badge :tone="tone[f.severity]" dot>{{ t(`notifications.severity.${f.severity}`) }}</Badge><strong>{{ findingTitle(f) }}</strong></div>
            <EvidenceList v-if="f.evidence.length" :items="f.evidence" :label="t('assistant.evidence')" />
          </li>
        </ul>
        <div v-if="diagnosis.plan" class="row"><Button variant="primary" @click="review(diagnosis.plan)">{{ t('assistant.review_plan') }}</Button></div>
        <p class="small faint">{{ t('logs.diagnose_note') }}</p>
      </div>
    </Card>

    <p v-if="isImageService(service)" class="small faint row" role="note" data-test="logs-untrusted"><ShieldAlert :size="12" aria-hidden="true" /> {{ t('logs.untrusted') }}</p>
    <LoadState :loading="loading" :error="error" :ready="!loading" :lines="8" @retry="load">
      <div ref="box" class="log" tabindex="0" role="log" :aria-label="t('logs.title')">
        <p v-if="!lines.length" class="muted pad">{{ t('logs.empty') }}</p>
        <div v-for="(l, i) in lines" :key="i" class="ln" :class="`st-${l.stream}`">
          <time :datetime="l.time" class="tm">{{ d(new Date(l.time), 'time') }}</time>
          <span class="tx"><span v-for="(seg, j) in ansiSegments(l.text)" :key="j" :class="seg.classes">{{ seg.text }}</span></span>
        </div>
      </div>
      <p v-if="truncated" class="small faint">{{ t('logs.truncated') }}</p>
      <p v-if="follow" class="small faint row"><Play :size="12" aria-hidden="true" /> {{ t('logs.following') }}</p>
      <p v-else class="small faint row"><Pause :size="12" aria-hidden="true" /> {{ t('logs.paused') }}</p>
    </LoadState>
  </div>
</template>

<style scoped>
.ans { white-space: pre-wrap; margin: 0; }
.finding { display: grid; gap: var(--sp-2); padding-top: var(--sp-3); border-top: 1px solid var(--border); }
.log { background: #0f1317; color: #e6e8ea; border-radius: var(--radius); padding: var(--sp-3); max-height: 32rem; min-height: 10rem; overflow: auto; font-family: var(--mono); font-size: 0.78rem; line-height: 1.5; }
.ln { display: grid; grid-template-columns: auto 1fr; gap: var(--sp-3); }
.tm { color: #8b95a1; white-space: nowrap; }
.tx { white-space: pre-wrap; overflow-wrap: anywhere; }
.st-stderr .tx { color: #ff9b93; }
.st-system .tx { color: #8bb8ff; }
.pad { padding: var(--sp-3); margin: 0; color: #b5bcc4; }
/* terminal colours of the program (ansiSegments), readable on the dark log background */
.ansi-black { color: #8b95a1; } .ansi-red { color: #ff7b72; } .ansi-green { color: #7ee787; } .ansi-yellow { color: #e3b341; }
.ansi-blue { color: #79c0ff; } .ansi-magenta { color: #d2a8ff; } .ansi-cyan { color: #76e3ea; } .ansi-white { color: #e6e8ea; }
.ansi-bright-black { color: #a5aeb8; } .ansi-bright-red { color: #ffa198; } .ansi-bright-green { color: #a6f0b0; } .ansi-bright-yellow { color: #f2cc60; }
.ansi-bright-blue { color: #a5d6ff; } .ansi-bright-magenta { color: #e2c5ff; } .ansi-bright-cyan { color: #b3f0ff; } .ansi-bright-white { color: #ffffff; }
.ansi-bold { font-weight: 700; } .ansi-dim { opacity: 0.65; } .ansi-italic { font-style: italic; } .ansi-underline { text-decoration: underline; }
</style>
