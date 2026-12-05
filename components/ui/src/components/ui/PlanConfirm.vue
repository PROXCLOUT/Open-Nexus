<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, Flame, ShieldCheck } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import type { PurgeNowSpec } from '@/composables/usePurgeNow'
import type { ApprovalSpec, ConfirmRequest } from '@/composables/useApi'
import { usePlanConfirm } from '@/composables/usePlanConfirm'
import { useDeletionPolicy } from '@/composables/useDeletionPolicy'
import { withReason } from '@/api/deletionReason'
import TextField from './TextField.vue'
import Dialog from './Dialog.vue'
import Button from './Button.vue'
import JobProgress from './JobProgress.vue'
import Skeleton from './Skeleton.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import PlanImpact from '@/components/domain/PlanImpact.vue'
import ImageQuotaBars from './ImageQuotaBars.vue'
import type { Job, Plan } from '@/api/types'

/** Plan, then confirm: nothing is executed before the explicit confirmation. Destructive plans are highlighted. */
const props = defineProps<{ title: string; request: ConfirmRequest; initialPlan?: Plan; approval?: ApprovalSpec; purgeNow?: PurgeNowSpec; policyHandled?: boolean }>()
const emit = defineEmits<{ close: []; done: [job: Job]; 'purge-now': [] }>()
const { can } = useAuth()
const { t } = useI18n()
const { plan, jobId, finished, error, busy, load, confirm, onJobDone } = usePlanConfirm(props.request, props.initialPlan, props.approval)

onMounted(load)

// Deletion policy of the operator (Einstellungen → Löschen & Bestätigung): shown in every destructive dialog, the reason asked for when the server will insist on it
const { policy, applies, reasonRequired } = useDeletionPolicy()
const reason = ref('')
const showPolicy = computed(() => applies.value && plan.value?.destructive === true && !props.purgeNow && !props.policyHandled)
const needReason = computed(() => showPolicy.value && reasonRequired.value)
const canConfirm = computed(() => !needReason.value || reason.value.trim().length >= 3)
const run = () => (showPolicy.value && reason.value.trim() !== '' ? withReason(reason.value, confirm) : confirm())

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
      <ImageQuotaBars v-if="plan.steps.some((s) => s.key === 'plan.image_quota')" :plan="plan" />
      <p v-if="plan.destructive" class="warn"><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('plan.destructive_warning') }}</strong></p>
      <div v-if="showPolicy && !jobId" class="policy" data-test="deletion-policy">
        <p class="policy-title"><ShieldCheck :size="16" aria-hidden="true" /> <strong>{{ t('deletion.policy.title') }}</strong></p>
        <ul class="small muted policy-list">
          <li>{{ t(reasonRequired ? 'deletion.policy.reason_required' : 'deletion.policy.reason_optional') }}</li>
          <li>{{ t(policy?.confirmMethod === 'passkey' ? 'deletion.policy.method_passkey' : 'deletion.policy.method_password') }}</li>
          <li>{{ t('deletion.policy.second_signature') }}</li>
        </ul>
        <TextField
          v-model="reason" :required="needReason" data-test="deletion-reason" :label="t('deletion.reason.label')"
          :hint="t('deletion.reason.hint')" :help="t('deletion.reason.help')" :example="t('deletion.reason.example')"
        />
      </div>
      <div v-if="purgeNow && !jobId && can('system.purge')" class="purge-opt">
        <p class="small muted">{{ t('purge.option_hint') }}</p>
        <Button size="s" variant="danger" :icon="Flame" @click="emit('purge-now')">{{ t('purge.option') }}</Button>
      </div>
    </template>
    <JobProgress v-if="jobId" :job-id="jobId" @done="done" />
    <template #footer>
      <Button v-if="!finished" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="plan && !jobId" :variant="plan.destructive ? 'danger' : 'primary'" :busy="busy" :disabled="!canConfirm" @click="run">{{ t('plan.confirm') }}</Button>
      <Button v-if="finished" variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.purge-opt { display: grid; gap: var(--sp-2); justify-items: start; border-top: 1px dashed var(--border); padding-top: var(--sp-3); }
.policy { display: grid; gap: var(--sp-2); border-top: 1px dashed var(--border); padding-top: var(--sp-3); }
.policy-title { display: flex; gap: var(--sp-2); align-items: center; margin: 0; }
.policy-list { margin: 0; padding-inline-start: var(--sp-5); display: grid; gap: var(--sp-1); }
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
</style>
