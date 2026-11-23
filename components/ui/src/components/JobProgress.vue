<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import type { Job } from '@/api/types'

const props = defineProps<{ jobId: string }>()
const emit = defineEmits<{ done: [job: Job] }>()
const { t, te } = useI18n()

const job = ref<Job>()
const failure = ref('')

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
const working = computed(() => !failure.value && job.value?.status !== 'succeeded' && job.value?.status !== 'failed')
const tone = computed(() => (failure.value || job.value?.status === 'failed' ? 'danger' : job.value?.status === 'succeeded' ? 'ok' : ''))
</script>

<template>
  <p role="status" aria-live="polite" class="job" :class="tone && `tone-${tone}`">
    <span v-if="working" class="spinner" aria-hidden="true" />
    {{ message }}
  </p>
</template>

<style scoped>
.job { display: flex; gap: .6rem; align-items: center; margin: 0; }
.tone-danger { color: var(--danger); font-weight: 600; }
.tone-ok { color: var(--ok); font-weight: 600; }
</style>
