<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Rocket, Undo2, GitBranch, Hammer, HeartPulse, ArrowRightLeft, Radio } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { Job, Service } from '@/api/types'

const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const table = useTable<import('@/api/types').S['Deployment']>((p) => unwrap(api.GET('/services/{serviceId}/deployments', { params: { path: { serviceId: props.service.id }, query: query(p) } })), { sort: '-createdAt', perPage: 15 })
const columns = computed(() => [
  { key: 'revision', label: t('deployments.revision') },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'createdAt', label: t('deployments.started'), sortable: true },
  { key: 'finishedAt', label: t('deployments.finished'), hideSmall: true },
  ...(can('service.deploy') ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

// Pipeline of the latest deployment. The API reports queued/running/succeeded/failed, so the build stage carries "running" and "failed".
const STAGES = [['source', GitBranch], ['build', Hammer], ['check', HeartPulse], ['switch', ArrowRightLeft], ['live', Radio]] as const
const latest = computed(() => table.items.value[0])
const pipeline = computed<HowStep[]>(() => {
  const st = latest.value?.status
  return STAGES.map(([id, icon], i) => ({
    id, icon, label: t(`deployments.stage.${id}`), hint: t(`deployments.stage.${id}_hint`),
    state: !st || st === 'rolled_back' ? 'todo' : st === 'succeeded' ? 'done' : st === 'queued' ? (i === 0 ? 'current' : 'todo') : i === 0 ? 'done' : i === 1 ? (st === 'failed' ? 'failed' : 'current') : 'todo',
  }))
})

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
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('deployments.intro_what')" :next="t('deployments.intro_next')" />
    <HowItWorks v-if="latest" :steps="pipeline" :label="t('deployments.pipeline')" />
    <p v-if="latest?.status === 'failed'" class="err" role="alert">{{ t('deployments.failed_next') }}</p>
    <JobProgress v-if="jobId" :job-id="jobId" @done="deployed" />
    <ListView :table="table" :columns="columns" :row-key="(d) => d.id" :caption="t('deployments.title')" :empty-title="t('deployments.empty')" :empty-text="t('deployments.empty_hint')" :empty-icon="Rocket" :searchable="false">
      <template v-if="can('service.deploy')" #actions><Button variant="primary" :icon="Rocket" :busy="busy" :disabled="!!jobId" @click="deploy">{{ t('deployments.deploy') }}</Button></template>
      <template #cell-revision="{ row }">
        <div class="row"><code>{{ (row.revision ?? row.ref ?? row.id).slice(0, 10) }}</code><Badge v-if="service.currentDeploymentId === row.id" tone="ok">{{ t('deployments.current') }}</Badge></div>
      </template>
      <template #cell-status="{ row }"><StatusBadge kind="deployment" :value="row.status" /></template>
      <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
      <template #cell-finishedAt="{ row }">{{ formatDate(row.finishedAt) }}</template>
      <template #cell-actions="{ row }">
        <Button v-if="row.status === 'succeeded' && service.currentDeploymentId !== row.id" size="s" variant="ghost" :icon="Undo2" @click="rollback(row.id)">{{ t('deployments.rollback') }}</Button>
      </template>
    </ListView>
  </div>
</template>
