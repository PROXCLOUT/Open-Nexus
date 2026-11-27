<script setup lang="ts">
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, Flame } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import type { ApprovalSpec, ConfirmRequest } from '@/composables/useApi'
import { usePlanConfirm } from '@/composables/usePlanConfirm'
import Dialog from './Dialog.vue'
import Button from './Button.vue'
import JobProgress from './JobProgress.vue'
import Skeleton from './Skeleton.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import PlanImpact from '@/components/domain/PlanImpact.vue'
import type { Job, Plan } from '@/api/types'

/** Plan, then confirm: nothing is executed before the explicit confirmation. Destructive plans are highlighted. */
const props = defineProps<{ title: string; request: ConfirmRequest; initialPlan?: Plan; approval?: ApprovalSpec; purgeNow?: PurgeNowSpec }>()
const emit = defineEmits<{ close: []; done: [job: Job]; 'purge-now': [] }>()
const { can } = useAuth()
const { t } = useI18n()
const { plan, jobId, finished, error, busy, load, confirm, onJobDone } = usePlanConfirm(props.request, props.initialPlan, props.approval)

onMounted(load)

function done(job: Job) {
  onJobDone(job)
  if (job.status === 'succeeded') emit('done', job)
}

</script>

<template>
  <Dialog :title="title" @close="emit('close')">
    <Skeleton v-if="!plan && !error" :lines="3" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="plan">
      <p class="muted">{{ t('plan.intro') }}</p>
      <PlanImpact v-if="plan.impact" :impact="plan.impact" />
      <PlanSteps :plan="plan" />
      <p v-if="plan.destructive" class="warn"><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('plan.destructive_warning') }}</strong></p>
      <div v-if="purgeNow && !jobId && can('system.purge')" class="purge-opt">
        <p class="small muted">{{ t('purge.option_hint') }}</p>
        <Button size="s" variant="danger" :icon="Flame" @click="emit('purge-now')">{{ t('purge.option') }}</Button>
      </div>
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
.purge-opt { display: grid; gap: var(--sp-2); justify-items: start; border-top: 1px dashed var(--border); padding-top: var(--sp-3); }
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
</style>
