<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CalendarClock, FlaskConical, Pause, Pencil, Play, Plus, ShieldAlert, ShieldCheck, Trash2, Activity, ClipboardList } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Tabs, { type TabItem } from '@/components/ui/Tabs.vue'
import BackupPolicyEditor from './BackupPolicyEditor.vue'
import BackupRunsList from './BackupRunsList.vue'
import RestoreTestsList from './RestoreTestsList.vue'
import BackupRestoreWizard from './BackupRestoreWizard.vue'
import type { S } from '@/api/types'

/**
 * Policies, runs and restore tests in one place. Operators see everything (also scope `system`); customers see the policies of their
 * subscription and only the target names offered to them (`targetRefs`, never endpoints).
 */
const props = defineProps<{ subscriptionId?: string; environmentId?: string }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const tab = ref('policies')
const tabs = computed<TabItem[]>(() => [
  { id: 'policies', label: t('backuptargets.policies'), icon: ClipboardList },
  { id: 'runs', label: t('backuptargets.runs'), icon: Activity },
  { id: 'tests', label: t('backuptargets.tests'), icon: FlaskConical },
])
const manage = computed(() => can('backup.manage'))
const table = useTable<S['BackupPolicy']>((p) => unwrap(api.GET('/backup-policies', { params: { query: query({ ...p, scopeType: props.environmentId ? 'environment' : props.subscriptionId ? 'subscription' : undefined, scopeId: props.environmentId ?? props.subscriptionId }) } })), { perPage: 10, sort: 'name', filters: ref({}) })
const editing = ref<S['BackupPolicy'] | 'new' | null>(null)
const restoring = ref<{ backupId: string; targetId: string } | null>(null)
const runsKey = ref(0)

const columns = computed(() => [
  { key: 'name', label: t('backuptargets.policy_name'), sortable: true },
  { key: 'scope', label: t('backuptargets.scope'), hideSmall: true },
  { key: 'schedule', label: t('backuptargets.schedule'), hideSmall: true },
  { key: 'targets', label: t('backuptargets.targets') },
  { key: 'rule321', label: t('backuptargets.rule'), hideSmall: true },
  { key: 'lastRunAt', label: t('backuptargets.last_run'), sortable: true, hideSmall: true },
  { key: 'status', label: t('backuptargets.run_status') },
  { key: 'actions', label: '', align: 'end' as const },
])
const statusTone = (s: string) => (s === 'ok' ? 'ok' : s === 'failing' ? 'danger' : 'neutral')
function runNow(p: S['BackupPolicy']) { void run(() => unwrap(api.POST('/backup-policies/{backupPolicyId}/run', { params: { path: { backupPolicyId: p.id } } })), t('backuptargets.run_done'), () => { void table.reload(); runsKey.value++ }) }
function testNow(p: S['BackupPolicy']) { void run(() => unwrap(api.POST('/backup-policies/{backupPolicyId}/restore-test', { params: { path: { backupPolicyId: p.id } } })), t('backuptargets.restore_test_done'), () => { void table.reload(); runsKey.value++ }) }
async function toggle(p: S['BackupPolicy']) {
  await unwrap(api.PATCH('/backup-policies/{backupPolicyId}', { params: { path: { backupPolicyId: p.id } }, body: { enabled: !p.enabled } as never }))
  push(p.enabled ? t('backuptargets.paused') : t('backuptargets.resumed'))
  void table.reload()
}
function remove(p: S['BackupPolicy']) {
  confirmPlan({
    title: t('backuptargets.policy_delete_title', { name: p.name }),
    request: (confirm) => api.DELETE('/backup-policies/{backupPolicyId}', { params: { path: { backupPolicyId: p.id } }, body: { confirm } }),
    onDone: () => { push(t('backuptargets.policy_deleted')); void table.reload() },
  })
}
function saved() { editing.value = null; push(t('backuptargets.policy_saved')); void table.reload() }
defineExpose({ reload: () => table.reload() })
</script>

<template>
  <div class="stack">
    <Tabs v-model="tab" :items="tabs" :label="t('backuptargets.policies_runs')" />
    <ListView v-if="tab === 'policies'" :table="table" :columns="columns" :row-key="(p) => p.id" :caption="t('backuptargets.policies')" :empty-title="t('backuptargets.policies_empty')" :empty-text="t('backuptargets.policies_empty_hint')" :empty-icon="ClipboardList" :searchable="false">
      <template #actions><Button v-if="manage" variant="primary" :icon="Plus" @click="editing = 'new'">{{ t('backuptargets.policy_new') }}</Button></template>
      <template #empty-action><Button v-if="manage" variant="primary" :icon="Plus" @click="editing = 'new'">{{ t('backuptargets.policy_new') }}</Button></template>
      <template #cell-name="{ row }"><strong>{{ row.name }}</strong><br /><span class="small muted">{{ row.includeDatabases ? t('backuptargets.with_db') : t('backuptargets.without_db') }}</span></template>
      <template #cell-scope="{ row }"><Badge>{{ t(`backuptargets.scope_${row.scope.type}`) }}</Badge></template>
      <template #cell-schedule="{ row }"><code>{{ row.schedule.cron }}</code><br /><span v-if="row.nextRunAt" class="small muted"><CalendarClock :size="12" aria-hidden="true" /> {{ formatDate(row.nextRunAt) }}</span></template>
      <template #cell-targets="{ row }"><span class="row"><Badge v-for="x in row.targetRefs" :key="x.id" :tone="x.status === 'ok' ? 'ok' : 'neutral'">{{ x.name }}</Badge></span></template>
      <template #cell-rule321="{ row }">
        <Badge :tone="row.rule321.satisfied ? 'ok' : 'warn'" :icon="row.rule321.satisfied ? ShieldCheck : ShieldAlert">{{ row.rule321.satisfied ? t('backuptargets.rule_ok_short') : t('backuptargets.rule_missing_short') }}</Badge>
      </template>
      <template #cell-lastRunAt="{ row }">{{ formatDate(row.lastRunAt, 'short') }}</template>
      <template #cell-status="{ row }"><Badge :tone="statusTone(row.status)" dot>{{ t(`backuptargets.pstatus_${row.status}`) }}</Badge></template>
      <template #cell-actions="{ row }">
        <div v-if="manage" class="row end">
          <Button size="s" variant="ghost" :icon="Play" @click="runNow(row)">{{ t('backuptargets.run_now') }}</Button>
          <Button size="s" variant="ghost" :icon="FlaskConical" @click="testNow(row)">{{ t('backuptargets.restore_test_now') }}</Button>
          <Button size="s" variant="ghost" :icon="row.enabled ? Pause : Play" @click="toggle(row)">{{ row.enabled ? t('backuptargets.pause') : t('backuptargets.resume') }}</Button>
          <Button size="s" variant="ghost" :icon="Pencil" @click="editing = row">{{ t('common.edit') }}</Button>
          <Button size="s" variant="ghost" :icon="Trash2" @click="remove(row)">{{ t('common.delete') }}</Button>
        </div>
      </template>
    </ListView>
    <BackupRunsList v-else-if="tab === 'runs'" :key="runsKey" :subscription-id="subscriptionId" :environment-id="environmentId" @restore="(b, tg) => (restoring = { backupId: b, targetId: tg })" />
    <RestoreTestsList v-else :key="runsKey" :subscription-id="subscriptionId" :environment-id="environmentId" />

    <BackupPolicyEditor v-if="editing" :policy="editing === 'new' ? undefined : editing" :subscription-id="subscriptionId" @close="editing = null" @saved="saved" />
    <BackupRestoreWizard v-if="restoring" :backup-id="restoring.backupId" :source-target-id="restoring.targetId" @close="restoring = null" @done="runsKey++" />
  </div>
</template>
