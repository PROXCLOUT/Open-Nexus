<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { FlaskConical, Download, ShieldAlert, TriangleAlert, ListTree } from 'lucide-vue-next'
import { api, unwrap, errorMessage, ApiError } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Switch from '@/components/ui/Switch.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import type { Job, S } from '@/api/types'

/**
 * Plan -> (optional test in staging) -> confirm for a batch of software updates.
 * Nothing changes before the explicit confirmation; the plan is bound to its `planHash` (N12: breaking jumps need `acknowledgeBreaking` per target).
 */
const props = defineProps<{ updates: S['SoftwareUpdate'][] }>()
const emit = defineEmits<{ close: []; done: [job: Job] }>()
const { t, te } = useI18n()
const { simple } = useAuth()

const acknowledged = reactive<Record<string, boolean>>({})
const trialInStaging = ref(false)
const overridePins = ref(false)
const when = ref<'maintenance_window' | 'now'>('maintenance_window')
const onError = ref<'continue' | 'stop'>('continue')

const plan = ref<S['BulkPlan']>()
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const jobId = ref('')
const finished = ref<Job>()

const key = (u: S['SoftwareUpdate']) => `${u.targetId}|${u.toVersion}`
const hasPlatform = computed(() => props.updates.some((u) => u.targetType === 'platform'))
const mixed = computed(() => hasPlatform.value && props.updates.some((u) => u.targetType !== 'platform'))
const breaking = computed(() => props.updates.filter((u) => u.breaking))
const trialAvailable = computed(() => props.updates.some((u) => u.trialInStagingAvailable))
const anyPinned = computed(() => props.updates.some((u) => u.pinned))
const missingAck = computed(() => breaking.value.some((u) => !acknowledged[key(u)]))

const body = (confirm: boolean): S['SoftwareApplyRequest'] => ({
  confirm,
  items: props.updates.map((u) => ({ targetId: u.targetId, toVersion: u.toVersion, acknowledgeBreaking: !!acknowledged[key(u)] })),
  trialInStaging: trialInStaging.value,
  when: hasPlatform.value ? 'maintenance_window' : when.value,
  overridePins: overridePins.value,
  onError: onError.value,
  ...(confirm && plan.value ? { planHash: plan.value.planHash } : {}),
})

async function loadPlan() {
  if (mixed.value) { error.value = errorMessage(new ApiError({ type: 'about:blank', status: 422, title: '', code: 'software.platform_not_batchable' })); loading.value = false; return }
  loading.value = true
  error.value = ''
  try { plan.value = (await unwrap(api.POST('/software/updates/apply', { body: body(false) }))) as S['BulkPlan'] } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
onMounted(loadPlan)

async function confirm() {
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/software/updates/apply', { body: body(true) }))) as Job
    jobId.value = job.id
  } catch (e) {
    error.value = errorMessage(e)
    // A changed plan (bulk.plan_changed) or version (update.version_changed) needs a fresh preview.
    if (e instanceof ApiError && ['bulk.plan_changed', 'update.version_changed'].includes(e.problem.code)) await loadPlan().then(() => { error.value = errorMessage(e) })
  } finally { busy.value = false }
}
function onJob(job: Job) { finished.value = job; if (job.status === 'succeeded') emit('done', job) }

const reason = (r?: S['BulkReason'] | null) => (r ? (te(r.code) ? t(r.code, r.params ?? {}) : r.code) : '')
const outcomeTone = { would_change: 'ok', skipped: 'neutral', forbidden: 'danger' } as const
const flow = computed<HowStep[]>(() => [
  { id: 'plan', label: t('software.flow.plan'), icon: ListTree },
  ...(trialInStaging.value ? [{ id: 'trial', label: t('software.flow.trial'), icon: FlaskConical }] : []),
  { id: 'apply', label: t('software.flow.apply'), icon: Download },
])
const flowCurrent = computed(() => (finished.value || jobId.value ? 'apply' : 'plan'))
const trialNote = computed(() => plan.value?.items.some((i) => i.outcome === 'skipped' && i.reason?.code === 'software.trial_unavailable'))
</script>

<template>
  <Dialog :title="t('software.apply.title', { count: updates.length })" size="l" @close="emit('close')">
    <HowItWorks :steps="flow" :current="flowCurrent" :label="t('software.flow.label')" />
    <p class="muted small">{{ simple ? t('software.apply.what.simple') : t('software.apply.what') }}</p>

    <div v-if="!jobId" class="opts">
      <Switch v-if="trialAvailable" v-model="trialInStaging" :label="t('software.apply.trial')" :hint="t('software.apply.trial_hint')" :help="t('software.apply.trial_help')" :example="t('software.apply.trial_example')" @update:model-value="loadPlan" />
      <Switch v-if="anyPinned" v-model="overridePins" :label="t('software.apply.pins')" :hint="t('software.apply.pins_hint')" :help="t('software.apply.pins_help')" :example="t('software.apply.pins_example')" @update:model-value="loadPlan" />
      <div v-if="!hasPlatform || updates.length > 1" class="row">
        <SelectField
          v-if="!hasPlatform" v-model="when" :label="t('software.apply.when')" :hint="t('software.apply.when_hint')" :help="t('software.apply.when_help')" :example="t('software.apply.when_example')"
          :options="[{ value: 'maintenance_window', label: t('software.apply.when_window') }, { value: 'now', label: t('software.apply.when_now') }]" @update:model-value="loadPlan()"
        />
        <SelectField
          v-if="updates.length > 1" v-model="onError" :label="t('software.apply.on_error')" :hint="t('software.apply.on_error_hint')" :help="t('software.apply.on_error_help')" :example="t('software.apply.on_error_example')"
          :options="[{ value: 'continue', label: t('software.apply.on_error_continue') }, { value: 'stop', label: t('software.apply.on_error_stop') }]" @update:model-value="loadPlan()"
        />
      </div>
      <fieldset v-if="breaking.length" class="breaking">
        <legend><TriangleAlert :size="16" aria-hidden="true" /> {{ t('software.apply.breaking_title') }}</legend>
        <p class="small">{{ t('software.apply.breaking_hint') }}</p>
        <label v-for="u in breaking" :key="key(u)" class="ack">
          <input v-model="acknowledged[key(u)]" type="checkbox" @change="loadPlan" />
          <span>{{ t('software.apply.ack', { name: u.name, from: u.fromVersion, to: u.toVersion }) }}</span>
        </label>
      </fieldset>
    </div>

    <Skeleton v-if="loading" :lines="4" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>

    <template v-if="plan && !loading && !jobId">
      <div class="totals" data-test="software-totals">
        <Badge tone="ok">{{ t('software.outcome.would_change') }}: {{ plan.totals.wouldChange }}</Badge>
        <Badge>{{ t('software.outcome.skipped') }}: {{ plan.totals.skipped }}</Badge>
        <Badge v-if="plan.totals.forbidden" tone="danger">{{ t('software.outcome.forbidden') }}: {{ plan.totals.forbidden }}</Badge>
      </div>
      <PlanSteps :plan="plan" />
      <ul class="items plain">
        <li v-for="i in plan.items" :key="i.id">
          <div class="row"><strong>{{ i.name }}</strong><Badge :tone="outcomeTone[i.outcome]">{{ t(`software.outcome.${i.outcome}`) }}</Badge></div>
          <p v-if="i.preview?.from && i.preview?.to && !simple" class="small muted mono">{{ i.preview.from }} → {{ i.preview.to }}</p>
          <p v-if="i.reason" class="small muted">{{ reason(i.reason) }}</p>
          <p v-for="(w, n) in i.warnings ?? []" :key="n" class="small warn"><ShieldAlert :size="13" aria-hidden="true" /> {{ te(w.key) ? t(w.key, w.params ?? {}) : w.key }}</p>
        </li>
      </ul>
      <p v-if="trialNote" class="small muted">{{ t('software.apply.trial_unavailable') }}</p>
      <p v-if="trialInStaging" class="small ok">{{ t('software.apply.trial_note') }}</p>
    </template>

    <JobProgress v-if="jobId" :job-id="jobId" @done="onJob" />
    <p v-if="finished" class="small"><RouterLink :to="`/bulk/${jobId}`">{{ t('software.apply.follow') }}</RouterLink></p>

    <template #footer>
      <Button v-if="!finished" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="plan && !jobId" variant="primary" :icon="trialInStaging ? FlaskConical : Download" :busy="busy" :disabled="loading || missingAck || !plan.totals.wouldChange" @click="confirm">
        {{ trialInStaging ? t('software.apply.confirm_trial') : t('software.apply.confirm') }}
      </Button>
      <Button v-if="finished" variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.opts { display: grid; gap: var(--sp-3); }
.breaking { border: 1px solid var(--warn); border-radius: var(--radius); padding: var(--sp-3) var(--sp-4); display: grid; gap: var(--sp-2); background: color-mix(in srgb, var(--warn) 7%, var(--surface)); }
.breaking legend { display: inline-flex; gap: var(--sp-2); align-items: center; font-weight: 650; color: var(--warn); padding: 0 var(--sp-2); }
.breaking p { margin: 0; }
.ack { display: flex; gap: var(--sp-2); align-items: flex-start; min-height: var(--touch); }
.ack input { margin-top: 0.25rem; width: 1.1rem; height: 1.1rem; }
.totals { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.items { display: grid; gap: var(--sp-2); }
.items li { padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.items p { margin: 0; }
.warn { color: var(--warn); display: flex; gap: var(--sp-1); align-items: center; }
.ok { color: var(--ok); }
</style>
