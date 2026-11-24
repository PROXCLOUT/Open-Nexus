<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, History, Copy, FolderOpen, Database } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { restoreBody, type RestoreMode } from '@/utils/backupTargets'
import { formatDate } from '@/utils/format'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import PlanImpact from '@/components/domain/PlanImpact.vue'
import SnapshotBrowser from './SnapshotBrowser.vue'
import type { Job, Plan, S } from '@/api/types'

/** Restore wizard: 1 what, 2 details (new name / files in the snapshot / databases), 3 plan with impact, 4 job. Nothing happens before the confirmation (N2: a snapshot before is part of the plan). */
const props = defineProps<{ backupId: string; sourceTargetId?: string | null }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()

const backup = ref<S['Backup']>()
const step = ref(1)
const mode = ref<RestoreMode>('in_place')
const newName = ref('')
const overwrite = ref(false)
const paths = ref<string[]>([])
const dbIds = ref<string[]>([])
const databases = ref<S['Service'][]>([])
const plan = ref<Plan>()
const jobId = ref('')
const finished = ref<Job>()
const busy = ref(false)
const error = ref('')

onMounted(async () => {
  try {
    backup.value = await unwrap(api.GET('/backups/{backupId}', { params: { path: { backupId: props.backupId } } }))
    const list = await unwrap(api.GET('/services', { params: { query: query({ environmentId: backup.value.environmentId, kind: 'database', perPage: 100 }) } }))
    databases.value = list.items
  } catch (e) { error.value = errorMessage(e) }
})

const modes: { id: RestoreMode; icon: typeof History }[] = [
  { id: 'in_place', icon: History }, { id: 'new_environment', icon: Copy }, { id: 'files', icon: FolderOpen }, { id: 'databases', icon: Database },
]
const nameOk = computed(() => /^[a-z][a-z0-9-]{1,61}[a-z0-9]$/.test(newName.value.trim()))
const detailsOk = computed(() => (mode.value === 'new_environment' ? nameOk.value : mode.value === 'files' ? paths.value.length > 0 : true))
const body = (confirm: boolean) => restoreBody({ mode: mode.value, confirm, newName: newName.value, paths: paths.value, overwrite: overwrite.value, serviceIds: dbIds.value, sourceTargetId: props.sourceTargetId })

function next() { if (mode.value === 'in_place') void loadPlan(); else step.value = 2 }
async function loadPlan() {
  busy.value = true
  error.value = ''
  try {
    plan.value = (await unwrap(api.POST('/backups/{backupId}/restore', { params: { path: { backupId: props.backupId } }, body: body(false) }))) as unknown as Plan
    step.value = 3
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
async function start() {
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/backups/{backupId}/restore', { params: { path: { backupId: props.backupId } }, body: body(true) }))) as unknown as Job
    jobId.value = job.id
    step.value = 4
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function done(job: Job) { finished.value = job; if (job.status === 'succeeded') emit('done') }
function toggleDb(id: string) { dbIds.value = dbIds.value.includes(id) ? dbIds.value.filter((x) => x !== id) : [...dbIds.value, id] }
</script>

<template>
  <Dialog :title="t('backuptargets.restore_title', { date: backup ? formatDate(backup.createdAt) : '' })" size="l" @close="emit('close')">
    <p class="small muted">{{ t('common.step', { current: step, total: 4 }) }}</p>
    <Skeleton v-if="!backup && !error" :lines="3" />
    <div v-else class="stack">
      <template v-if="step === 1">
        <StepIntro :what="t('backuptargets.r1_what')" :next="t('backuptargets.r1_next')" />
        <fieldset class="modes">
          <legend class="sr-only">{{ t('backuptargets.restore_mode') }}</legend>
          <label v-for="m in modes" :key="m.id" class="mode" :class="{ on: mode === m.id }">
            <input v-model="mode" type="radio" name="rmode" :value="m.id" />
            <component :is="m.icon" :size="20" aria-hidden="true" />
            <span><strong>{{ t(`backuptargets.mode_${m.id}`) }}</strong><br /><span class="small muted">{{ t(`backuptargets.mode_${m.id}_hint`) }}</span></span>
          </label>
        </fieldset>
      </template>

      <template v-else-if="step === 2">
        <StepIntro :what="t(`backuptargets.r2_what_${mode}`)" :next="t('backuptargets.r2_next')" />
        <TextField v-if="mode === 'new_environment'" v-model="newName" :label="t('backuptargets.new_env_name')" :hint="t('backuptargets.new_env_name_hint')" :help="t('backuptargets.new_env_name_help')" :example="t('backuptargets.new_env_name_example')" :error="newName && !nameOk ? t('backuptargets.err_env_name') : ''" mono required />
        <template v-else-if="mode === 'files'">
          <SnapshotBrowser v-model="paths" :backup-id="backupId" />
          <Switch v-model="overwrite" :label="t('backuptargets.overwrite')" :hint="t('backuptargets.overwrite_hint')" :help="t('backuptargets.overwrite_help')" />
        </template>
        <template v-else-if="mode === 'databases'">
          <p class="small muted">{{ t('backuptargets.db_hint') }}</p>
          <ul class="dbs" role="list">
            <li v-for="d in databases" :key="d.id"><label class="check"><input type="checkbox" :checked="dbIds.includes(d.id)" @change="toggleDb(d.id)" /> <strong>{{ d.name }}</strong></label></li>
            <li v-if="!databases.length" class="muted small">{{ t('backuptargets.db_none') }}</li>
          </ul>
          <p class="small muted">{{ dbIds.length ? t('backuptargets.db_selected', { n: dbIds.length }) : t('backuptargets.db_all') }}</p>
        </template>
      </template>

      <template v-else-if="step === 3">
        <StepIntro :what="t('backuptargets.r3_what')" :next="t('backuptargets.r3_next')" />
        <Skeleton v-if="!plan" :lines="3" />
        <template v-else>
          <PlanImpact v-if="plan.impact" :impact="plan.impact" />
          <PlanSteps :plan="plan" />
          <p v-if="plan.destructive" class="warn"><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('plan.destructive_warning') }}</strong></p>
        </template>
      </template>

      <template v-else>
        <JobProgress :job-id="jobId" @done="done" />
      </template>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </div>

    <template #footer>
      <Button v-if="step < 4" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button v-if="step === 2" variant="ghost" @click="step = 1">{{ t('common.back') }}</Button>
      <Button v-if="step === 1" variant="primary" :disabled="!backup" @click="next">{{ t('common.next') }}</Button>
      <Button v-else-if="step === 2" variant="primary" :disabled="!detailsOk" :busy="busy" @click="loadPlan">{{ t('backuptargets.review_plan') }}</Button>
      <Button v-else-if="step === 3 && plan" :variant="plan.destructive ? 'danger' : 'primary'" :busy="busy" @click="start">{{ t('plan.confirm') }}</Button>
      <Button v-else-if="step === 4 && finished" variant="primary" @click="emit('close')">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.modes { border: 0; padding: 0; margin: 0; display: grid; gap: var(--sp-2); }
.mode { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); cursor: pointer; }
.mode.on { border-color: var(--accent); background: color-mix(in srgb, var(--accent) 7%, var(--surface)); }
.mode > svg, .mode > input { flex: none; }
.dbs { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-2); }
.check { display: flex; gap: var(--sp-2); align-items: center; }
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
</style>
