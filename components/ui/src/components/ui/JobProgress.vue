<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle, Loader2, Clock } from 'lucide-vue-next'
import { api, unwrap, errorMessage } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import JobAskAi from '@/components/domain/JobAskAi.vue'
import JobLog from '@/components/ui/JobLog.vue'
import type { Job } from '@/api/types'

/** Honest job state: shows what the server reports (queued, running, done, failed with translated reason). Announced via aria-live. */
/** `openLog`: show the step log from the start (test run); otherwise it opens by itself when the job fails. */
const props = defineProps<{ jobId: string; openLog?: boolean }>()
const emit = defineEmits<{ done: [job: Job] }>()
const { t, te } = useI18n()

const job = ref<Job>()
const failure = ref('')
const logOpen = ref(props.openLog ?? false)
watch(() => job.value?.status, (status) => { if (status === 'failed' && job.value?.hasLog) logOpen.value = true })

const { stop } = usePolling(async () => {
  try {
    job.value = await unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: props.jobId } } }))
  } catch (e) {
    failure.value = errorMessage(e)
    return
  }
  if (job.value.status === 'succeeded' || job.value.status === 'failed') {
    stop()
    emit('done', job.value)
  }
}, 1500)

const state = computed(() => (failure.value || job.value?.status === 'failed' ? 'failed' : (job.value?.status ?? 'queued')))
const message = computed(() => {
  if (failure.value) return failure.value
  const j = job.value
  if (!j) return t('job.status.queued')
  if (j.status === 'failed') {
    const code = j.error?.code
    return code && te(code) ? t(code, j.error?.params ?? {}) : t('job.status.failed')
  }
  return t(`job.status.${j.status}`)
})
const icon = computed(() => ({ succeeded: CheckCircle2, failed: XCircle, running: Loader2, queued: Clock })[state.value] ?? Loader2)
</script>

<template>
  <div class="wrap">
    <p role="status" aria-live="polite" class="job" :class="`s-${state}`">
      <component :is="icon" :size="18" aria-hidden="true" :class="{ spin: state === 'running' }" />
      <span>{{ message }}</span>
    </p>
    <DiagnosisCard v-if="job?.status === 'failed' && job.diagnosis" :diagnosis="job.diagnosis" compact />
    <JobAskAi v-if="job?.status === 'failed'" :job-id="job.id" />
    <details v-if="job?.hasLog || openLog" class="logbox" :open="logOpen" @toggle="logOpen = ($event.target as HTMLDetailsElement).open">
      <summary>{{ t('joblog.show') }}</summary>
      <JobLog v-if="logOpen" :job-id="jobId" />
    </details>
  </div>
</template>

<style scoped>
.wrap { display: grid; gap: var(--sp-2); }
.job { display: flex; gap: var(--sp-2); align-items: center; margin: 0; min-height: 1.5rem; }
.s-failed { color: var(--danger); font-weight: 600; }
.s-succeeded { color: var(--ok); font-weight: 600; }
summary { cursor: pointer; font-weight: 600; margin-bottom: var(--sp-2); }
.logbox { min-width: 0; }
.spin { animation: spin 1s linear infinite; }
@keyframes spin { to { transform: rotate(360deg); } }
</style>
