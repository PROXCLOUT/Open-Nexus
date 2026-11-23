<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { errorMessage, unwrap, type ConfirmRequest } from '@/composables/useApi'
import Dialog from './Dialog.vue'
import Button from './Button.vue'
import JobProgress from './JobProgress.vue'
import type { Job, Plan } from '@/api/types'

const props = defineProps<{ title: string; request: ConfirmRequest }>()
const emit = defineEmits<{ close: []; done: [job: Job] }>()
const { t, te } = useI18n()

const plan = ref<Plan>()
const jobId = ref('')
const finished = ref<Job>()
const error = ref('')
const busy = ref(false)

async function call(confirm: boolean) {
  busy.value = true
  error.value = ''
  try {
    return await unwrap(props.request(confirm))
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

onMounted(async () => { plan.value = (await call(false)) as Plan | undefined })

async function confirm() {
  const job = (await call(true)) as Job | undefined
  if (job) jobId.value = job.id
}

function onDone(job: Job) {
  finished.value = job
  if (job.status === 'succeeded') emit('done', job)
}

// Steps arrive as i18n keys; accept both `plan.x` and `x`.
function stepText(step: { key: string; params?: Record<string, unknown> }) {
  const key = te(step.key) ? step.key : `plan.${step.key}`
  return te(key) ? t(key, step.params ?? {}) : step.key
}
</script>

<template>
  <Dialog :title="title" @close="emit('close')">
    <p v-if="!plan && !error" role="status"><span class="spinner" aria-hidden="true" /> {{ t('plan.loading') }}</p>
    <p v-if="error" class="error-text" role="alert">{{ error }}</p>
    <template v-if="plan">
      <p>{{ t('plan.intro') }}</p>
      <ol class="steps" :class="{ destructive: plan.destructive }">
        <li v-for="(step, i) in plan.steps" :key="i">{{ stepText(step) }}</li>
      </ol>
      <p v-if="plan.destructive" class="error-text"><strong>{{ t('plan.destructive_warning') }}</strong></p>
    </template>
    <JobProgress v-if="jobId" :job-id="jobId" @done="onDone" />
    <template #footer>
      <Button v-if="!finished" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="plan && !jobId" :variant="plan.destructive ? 'danger' : 'primary'" :busy="busy" @click="confirm">{{ t('plan.confirm') }}</Button>
      <Button v-if="finished" variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.steps { padding-left: 1.25rem; display: grid; gap: .4rem; }
.steps.destructive { border-left: 4px solid var(--danger); padding-left: 2rem; }
.error-text { color: var(--danger); }
</style>
