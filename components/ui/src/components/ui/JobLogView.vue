<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, Clock, Copy, Download, Loader2, MinusCircle, XCircle } from 'lucide-vue-next'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import { useToasts } from '@/composables/useToasts'
import { elapsedMs, formatDuration, isLive, logToText, type JobLogData, type JobLogEntry } from '@/components/ui/jobLog'

/**
 * The step-by-step log of a job: every step with status, time and duration; a failing nexusd call with operation, code and nexusd's message; a script
 * with its output (stdout/stderr, secrets already `***`). Content is data and always rendered as text. A running step shows "läuft …" and its elapsed
 * time (nexusd answers a script only when it ends); the view scrolls with new lines unless the reader scrolled up.
 */
const props = defineProps<{ log: JobLogData; now?: number }>()
const { t, te } = useI18n()
const { push } = useToasts()

const tick = ref(props.now ?? Date.now())
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => { if (props.now === undefined) timer = setInterval(() => (tick.value = Date.now()), 1000) })
onBeforeUnmount(() => clearInterval(timer))

const live = computed(() => isLive(props.log))
const scroller = ref<HTMLElement>()
const stick = ref(true)
function onScroll() {
  const el = scroller.value
  if (el) stick.value = el.scrollHeight - el.scrollTop - el.clientHeight < 24
}
watch(() => [props.log.entries.length, props.log.entries.map((e) => e.status + (e.run?.stdout.length ?? 0)).join()], async () => {
  if (!stick.value) return
  await nextTick()
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight
}, { flush: 'post' })

const icons = { ok: CheckCircle2, failed: XCircle, running: Loader2, skipped: MinusCircle } as const
const tones = { ok: 'ok', failed: 'danger', running: 'info', skipped: 'neutral' } as const
const label = (e: JobLogEntry) => (te(`joblog.step.${e.step}`) ? t(`joblog.step.${e.step}`) : e.step)
const time = (iso: string) => (iso ? new Date(iso).toLocaleTimeString(undefined, { hour12: false }) : '')

async function copy() {
  try {
    await navigator.clipboard.writeText(logToText(props.log))
    push(t('common.copied'))
  } catch {
    push(t('common.copy_failed'), 'danger')
  }
}
function download() {
  const url = URL.createObjectURL(new Blob([logToText(props.log)], { type: 'text/plain;charset=utf-8' }))
  const a = document.createElement('a')
  a.href = url
  a.download = `job-${props.log.jobId}.log`
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <section class="joblog" :aria-label="t('joblog.title')">
    <header class="bar">
      <h4>{{ t('joblog.title') }}</h4>
      <Badge v-if="live" tone="info" :icon="Loader2">{{ t('joblog.live') }}</Badge>
      <span class="grow" />
      <Button size="s" :icon="Copy" safe :disabled="!log.entries.length" @click="copy">{{ t('joblog.copy') }}</Button>
      <Button size="s" :icon="Download" safe :disabled="!log.entries.length" @click="download">{{ t('joblog.download') }}</Button>
    </header>
    <p v-if="!log.entries.length" class="muted"><Clock :size="14" aria-hidden="true" /> {{ t('joblog.empty') }}</p>
    <div v-else ref="scroller" class="scroll" tabindex="0" :aria-label="t('joblog.title')" @scroll="onScroll">
      <p v-if="log.truncated" class="muted small">{{ t('joblog.truncated') }}</p>
      <ol class="steps">
        <li v-for="e in log.entries" :key="e.seq" class="step" :class="`s-${e.status}`">
          <div class="head">
            <component :is="icons[e.status]" :size="16" aria-hidden="true" :class="['ico', { spin: e.status === 'running' }]" />
            <strong>{{ label(e) }}</strong>
            <Badge :tone="tones[e.status]">{{ t(`joblog.status.${e.status}`) }}</Badge>
            <code v-if="e.op" class="op">{{ e.op }}</code>
            <span v-if="e.attempt > 1" class="muted small">{{ t('joblog.attempt', { n: e.attempt }) }}</span>
            <span class="grow" />
            <span v-if="e.status === 'running'" class="muted small mono">{{ t('joblog.running', { time: formatDuration(elapsedMs(e, tick)) }) }}</span>
            <span v-else-if="e.durationMs != null && e.status !== 'skipped'" class="muted small mono">{{ formatDuration(e.durationMs) }}</span>
            <span class="muted small mono">{{ time(e.startedAt) }}<template v-if="e.finishedAt && e.status !== 'skipped'"> – {{ time(e.finishedAt) }}</template></span>
          </div>
          <p v-if="e.detail" class="detail muted small">{{ e.detail }}</p>
          <div v-if="e.error" class="err" role="alert">
            <strong>{{ e.error.code }}</strong><span v-if="e.error.httpStatus > 0" class="muted"> ({{ `HTTP ${e.error.httpStatus}` }})</span>
            <pre v-if="e.error.message && e.error.message !== e.error.code" class="msg">{{ e.error.message }}</pre>
          </div>
          <div v-if="e.run" class="run">
            <p class="muted small">
              {{ t('joblog.exit', { code: e.run.exitCode }) }}
              <template v-if="e.run.timedOut"> · {{ t('joblog.timed_out') }}</template>
              <template v-if="e.run.truncated"> · {{ t('joblog.output_truncated') }}</template>
            </p>
            <template v-for="stream in (['stdout', 'stderr'] as const)" :key="stream">
              <pre v-if="e.run[stream]" class="out" :class="stream" tabindex="0" :aria-label="t(`joblog.${stream}`)"><code>{{ e.run[stream] }}</code></pre>
            </template>
            <p v-if="!e.run.stdout && !e.run.stderr" class="muted small">{{ t('joblog.no_output') }}</p>
          </div>
        </li>
      </ol>
    </div>
  </section>
</template>

<style scoped>
.joblog { display: grid; gap: var(--sp-2); min-width: 0; }
.bar { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
h4 { margin: 0; }
.grow { flex: 1; }
.scroll { max-height: 32rem; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); padding: var(--sp-3); font-family: var(--mono); }
.steps { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-3); }
.step { display: grid; gap: var(--sp-1); padding-left: var(--sp-3); border-left: 3px solid var(--border-strong); }
.s-ok { border-left-color: var(--ok); }
.s-failed { border-left-color: var(--danger); }
.s-running { border-left-color: var(--info, var(--accent)); }
.head { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.ico { flex: none; }
.s-ok .ico { color: var(--ok); }
.s-failed .ico { color: var(--danger); }
.op { font-size: var(--fs-xs); color: var(--text-2); }
.detail { margin: 0; overflow-wrap: anywhere; }
.err { color: var(--danger); font-size: 0.8125rem; }
.msg, .out { margin: var(--sp-1) 0 0; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 0.8125rem; line-height: 1.5; }
.msg { color: var(--text); }
.out { padding: var(--sp-2) var(--sp-3); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); max-height: 18rem; overflow: auto; }
.out.stderr { border-color: color-mix(in srgb, var(--danger) 40%, var(--border)); }
.run p { margin: 0; }
.mono { font-family: var(--mono); }
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
</style>
