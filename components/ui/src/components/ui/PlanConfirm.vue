<script setup lang="ts">
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle } from 'lucide-vue-next'
import type { ConfirmRequest } from '@/composables/useApi'
import { usePlanConfirm } from '@/composables/usePlanConfirm'
import Dialog from './Dialog.vue'
import Button from './Button.vue'
import JobProgress from './JobProgress.vue'
import Skeleton from './Skeleton.vue'
import type { Job, Plan } from '@/api/types'

/** Plan, then confirm: nothing is executed before the explicit confirmation. Destructive plans are highlighted. */
const props = defineProps<{ title: string; request: ConfirmRequest; initialPlan?: Plan }>()
const emit = defineEmits<{ close: []; done: [job: Job] }>()
const { t, te } = useI18n()
const { plan, jobId, finished, error, busy, load, confirm, onJobDone } = usePlanConfirm(props.request, props.initialPlan)

onMounted(load)

function done(job: Job) {
  onJobDone(job)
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
    <Skeleton v-if="!plan && !error" :lines="3" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="plan">
      <p class="muted">{{ t('plan.intro') }}</p>
      <ol class="steps" :class="{ destructive: plan.destructive }">
        <li v-for="(step, i) in plan.steps" :key="i">{{ stepText(step) }}</li>
      </ol>
      <p v-if="plan.destructive" class="warn"><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('plan.destructive_warning') }}</strong></p>
    </template>
    <JobProgress v-if="jobId" :job-id="jobId" @done="done" />
    <template #footer>
      <Button v-if="!finished" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="plan && !jobId" :variant="plan.destructive ? 'danger' : 'primary'" :busy="busy" @click="confirm">{{ t('plan.confirm') }}</Button>
      <Button v-if="finished" variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.steps { margin: 0; padding-left: 1.4rem; display: grid; gap: var(--sp-2); }
.steps.destructive { border-left: 3px solid var(--danger); padding-left: 2.2rem; }
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
</style>
