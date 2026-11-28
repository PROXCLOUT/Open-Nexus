<script setup lang="ts">
import { ref } from 'vue'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import JobLogView from '@/components/ui/JobLogView.vue'
import { isLive, type JobLogData } from '@/components/ui/jobLog'

/** Loads the log of a job and refreshes it every 2 s while the job runs (and once after it ended); the log stays readable after a failure. */
const props = defineProps<{ jobId: string }>()
const log = ref<JobLogData>()
const failure = ref('')

const { stop } = usePolling(async () => {
  try {
    log.value = (await unwrap(api.GET('/jobs/{jobId}/log', { params: { path: { jobId: props.jobId } } }))) as JobLogData
    failure.value = ''
  } catch (e) {
    failure.value = errorMessage(e)
    return
  }
  if (log.value && !isLive(log.value)) stop()
}, 2000)
</script>

<template>
  <JobLogView v-if="log" :log="log" />
  <p v-else-if="failure" class="err" role="alert">{{ failure }}</p>
</template>
