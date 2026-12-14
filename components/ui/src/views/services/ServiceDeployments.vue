<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Rocket, Undo2, GitBranch, Hammer, HeartPulse, ArrowRightLeft, Eye, Fingerprint } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import UploadDeploy from './UploadDeploy.vue'
import type { Job, S, Service } from '@/api/types'

type Deployment = S['Deployment']
const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const table = useTable<Deployment>((p) => unwrap(api.GET('/services/{serviceId}/deployments', { params: { path: { serviceId: props.service.id }, query: query(p) } })), { sort: '-createdAt', perPage: 15 })
const columns = computed(() => [
  { key: 'revision', label: t('deployments.revision') },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'trigger', label: t('deployments.trigger'), hideSmall: true },
  { key: 'createdAt', label: t('deployments.started'), sortable: true },
  { key: 'finishedAt', label: t('deployments.finished'), hideSmall: true },
  ...(can('service.deploy') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

const latest = computed(() => table.items.value[0])
const active = computed(() => ['queued', 'running', 'verifying'].includes(latest.value?.status ?? ''))
// A deployment in flight changes on its own: refresh while something is queued, running or being observed.
usePolling(() => { if (active.value) return table.reload() }, 3000)

/**
 * Pipeline of the latest deployment (N10), driven by the real status and `health`:
 * source -> build -> check (health check passes) -> observe (stable for `observeSeconds`) -> switch (traffic moves only afterwards).
 * `rolled_back` means the check or observation failed and the old version stayed live.
 */
const STAGES = [['source', GitBranch], ['build', Hammer], ['check', HeartPulse], ['observe', Eye], ['switch', ArrowRightLeft]] as const
const health = computed(() => latest.value?.health ?? null)
const observe = computed(() => ({ seen: health.value?.observedFor ?? 0, total: health.value?.observeSeconds ?? 0 }))
const pipeline = computed<HowStep[]>(() => {
  const d = latest.value
  const st = d?.status
  // index of the stage that is current (running) or failed
  const failedAt = d?.health?.status === 'failing' || (d?.health?.restarts ?? 0) > 0 || st === 'rolled_back' ? (d?.health?.observedFor ? 3 : 2) : 1
  const at = st === 'queued' ? 0 : st === 'running' ? (d?.health ? 2 : 1) : st === 'verifying' ? 3 : -1
  return STAGES.map(([id, icon], i) => {
    let state: HowStep['state'] = 'todo'
    if (!st) state = 'todo'
    else if (st === 'succeeded') state = 'done'
    else if (st === 'failed' || st === 'rolled_back') state = i < failedAt ? 'done' : i === failedAt ? 'failed' : 'todo'
    else state = i < at ? 'done' : i === at ? 'current' : 'todo'
    const hint = id === 'check' && d?.health ? t('pipeline.check_hint', { path: d.health.checkPath, restarts: d.health.restarts })
      : id === 'observe' && d?.health?.observeSeconds ? t('pipeline.observe_hint', { seen: observe.value.seen, total: observe.value.total })
        : id === 'switch' && st === 'rolled_back' ? t('pipeline.switch_not') : t(`deployments.stage.${id}_hint`)
    return { id, icon, label: t(`deployments.stage.${id}`), hint, state }
  })
})

const isUpload = computed(() => props.service.app?.source?.type === 'upload')
const jobId = ref('')
const busy = ref(false)
async function deploy() {
  busy.value = true
  try {
    const job = (await unwrap(api.POST('/services/{serviceId}/deployments', { params: { path: { serviceId: props.service.id } }, body: {} }))) as Job
    jobId.value = job.id
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = false }
}
function deployed(job: Job) {
  jobId.value = ''
  push(job.status === 'succeeded' ? t('deployments.done') : t('job.status.failed'), job.status === 'succeeded' ? 'ok' : 'danger')
  void table.reload()
  emit('changed')
}
function rollback(id: string) {
  confirmPlan({
    title: t('deployments.rollback_title'),
    request: (confirm) => api.POST('/services/{serviceId}/rollback', { params: { path: { serviceId: props.service.id } }, body: { confirm, deploymentId: id } }),
    onDone: () => { push(t('deployments.rolled_back')); void table.reload(); emit('changed') },
  })
}
const short = (s?: string | null) => (s ? s.slice(0, 12) : '')
</script>

<template>
  <div class="stack">
    <section v-if="isUpload && can('service.deploy')" class="newver">
      <h3>{{ t('upload.new_version') }}</h3>
      <UploadDeploy :service-id="service.id" @deployed="() => { void table.reload(); emit('changed') }" />
    </section>
    <StepIntro :what="t('deployments.intro_what')" :next="t('deployments.intro_next')" />
    <HowItWorks v-if="latest" :steps="pipeline" :label="t('deployments.pipeline')" />
    <div v-if="latest?.status === 'verifying' && health?.observeSeconds" class="obs" role="status">
      <label class="small">{{ t('pipeline.observing') }} <progress :value="observe.seen" :max="observe.total" /></label>
      <p class="small muted">{{ t('pipeline.observe_note', { seen: observe.seen, total: observe.total }) }}</p>
    </div>
    <p v-if="latest?.status === 'rolled_back'" class="note" role="status">{{ t('pipeline.rolled_back_note') }}</p>
    <DiagnosisCard v-if="latest?.diagnosis && (latest.status === 'failed' || latest.status === 'rolled_back')" :diagnosis="latest.diagnosis" @done="() => { void table.reload(); emit('changed') }" />
    <p v-else-if="latest?.status === 'failed'" class="err" role="alert">{{ t('deployments.failed_next') }}</p>
    <section v-if="latest?.provenance" class="prov" :aria-label="t('deploy.provenance')">
      <h3><Fingerprint :size="16" aria-hidden="true" /> {{ t('deploy.provenance') }}</h3>
      <dl class="kv">
        <dt>{{ t('deploy.trigger') }}</dt><dd>{{ t(`deploy.trigger.${latest.provenance.trigger}`) }}</dd>
        <dt>{{ t('deploy.actor') }}</dt><dd>{{ t(`deploy.actor.${latest.provenance.actor.type}`) }} <code>{{ latest.provenance.actor.id }}</code></dd>
        <template v-if="latest.provenance.commit"><dt>{{ t('deploy.commit') }}</dt><dd><code>{{ short(latest.provenance.commit) }}</code></dd></template>
        <template v-if="latest.provenance.imageDigest"><dt>{{ t('deploy.image_digest') }}</dt><dd><code>{{ latest.provenance.imageDigest }}</code></dd></template>
        <template v-if="latest.provenance.sbomRef"><dt>{{ t('deploy.sbom') }}</dt><dd><code>{{ latest.provenance.sbomRef }}</code></dd></template>
      </dl>
    </section>
    <JobProgress v-if="jobId" :job-id="jobId" @done="deployed" />
    <ListView :table="table" :columns="columns" :row-key="(d) => d.id" :caption="t('deployments.title')" :empty-title="t('deployments.empty')" :empty-text="t('deployments.empty_hint')" :empty-icon="Rocket" :searchable="false">
      <template v-if="can('service.deploy') && !isUpload" #actions><Button variant="primary" :icon="Rocket" :busy="busy" :disabled="!!jobId || active" @click="deploy">{{ t('deployments.deploy') }}</Button></template>
      <template #cell-revision="{ row }">
        <div class="row"><code>{{ (row.revision ?? row.ref ?? row.id).slice(0, 10) }}</code><Badge v-if="service.currentDeploymentId === row.id" tone="ok">{{ t('deployments.current') }}</Badge></div>
      </template>
      <template #cell-status="{ row }"><StatusBadge kind="deployment" :value="row.status" /></template>
      <template #cell-trigger="{ row }">{{ row.provenance ? t(`deploy.trigger.${row.provenance.trigger}`) : '' }}</template>
      <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
      <template #cell-finishedAt="{ row }">{{ formatDate(row.finishedAt) }}</template>
      <template #cell-actions="{ row }">
        <Button v-if="row.status === 'succeeded' && service.currentDeploymentId !== row.id" size="s" variant="ghost" :icon="Undo2" @click="rollback(row.id)">{{ t('deployments.rollback') }}</Button>
      </template>
    </ListView>
  </div>
</template>

<style scoped>
.newver { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius); }
.newver h3 { margin: 0; font-size: var(--fs); }
.obs { display: grid; gap: var(--sp-1); }
.obs p { margin: 0; }
.note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
.prov { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius); }
.prov h3 { display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs); margin: 0; }
.prov dd code { overflow-wrap: anywhere; }
</style>
