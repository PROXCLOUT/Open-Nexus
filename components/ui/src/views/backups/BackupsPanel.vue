<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { DatabaseBackup, Download, History, ShieldCheck, ShieldAlert, Plus, Trash2, FlaskConical, RefreshCw } from 'lucide-vue-next'
import { api, unwrap } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useToasts } from '@/composables/useToasts'
import { listBackups } from '@/api/lists'
import BackupCreateDialog from '@/components/domain/BackupCreateDialog.vue'
import BackupPoliciesPanel from '@/components/backup/BackupPoliciesPanel.vue'
import BackupRestoreWizard from '@/components/backup/BackupRestoreWizard.vue'
import { formatBytes, formatDate } from '@/utils/format'
import { downloadError, saveDownload } from '@/utils/download'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Card from '@/components/ui/Card.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Pagination from '@/components/ui/Pagination.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import type { Backup, Job } from '@/api/types'

/** Backups (global list, filtered by subscription, project or environment) as a timeline: pick a point, review the plan, restore. A backup only counts after a restore test. */
const props = defineProps<{ subscriptionId?: string; projectId?: string; environmentId?: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ kind: '' })
const table = useTable<Backup>((p) => listBackups({ ...p, subscriptionId: props.subscriptionId, projectId: props.projectId, environmentId: props.environmentId }), { perPage: 10, sort: '-createdAt', filters })
const creating = ref(false)
const manage = computed(() => can('backup.manage'))
const kinds = ['manual', 'scheduled', 'pre-deploy', 'pre-restore']
const verifiedCount = computed(() => table.items.value.filter((b) => b.restoreTestResult === 'passed').length)

function created(job: Job) {
  creating.value = false
  void run(async () => job, t('backups.created'), () => table.reload())
}
const restoring = ref<string | null>(null)
function restore(b: Backup) { restoring.value = b.id }
function test(b: Backup) { void run(() => unwrap(api.POST('/backups/{backupId}/restore-test', { params: { path: { backupId: b.id } } })), t('backups.test_done'), () => table.reload()) }
const downloading = ref<string | null>(null)
/** One-time link (re-authentication is asked automatically), then the archive streams to the browser. */
async function download(b: Backup) {
  downloading.value = b.id
  try {
    const link = await unwrap(api.POST('/backups/{backupId}/download', { params: { path: { backupId: b.id } } }))
    const name = await saveDownload(link.url, `backup-${b.id.slice(-8)}.tar.gz`)
    push(t('backups.downloaded', { name, sha: link.sha256 }))
  } catch (err) { push(downloadError(err), 'danger') } finally { downloading.value = null }
}
function remove(b: Backup) {
  confirmPlan({
    title: t('backups.delete_title', { label: b.label }),
    approval: { op: 'snapshot.delete', target: { type: 'backup', id: b.id } },
    request: (confirm, approval) => api.DELETE('/backups/{backupId}', { params: { path: { backupId: b.id } }, body: { confirm, ...(approval ? { approval } : {}) } }),
    onDone: () => { push(t('backups.deleted')); void table.reload() },
  })
}
</script>

<template>
  <div class="stack">
    <Card>
      <div class="row between">
        <p class="note"><ShieldCheck :size="18" aria-hidden="true" /> {{ simple ? t('backups.rule.simple') : t('backups.rule') }}</p>
        <div class="row">
          <SelectField v-model="filters.kind" class="flt" :label="t('backups.kind')" :empty="t('common.all')" :options="kinds.map((k) => ({ value: k, label: t(`backups.kind_${k}`) }))" />
          <Button v-if="manage" variant="primary" :icon="Plus" @click="creating = true">{{ t('backups.create') }}</Button>
        </div>
      </div>
    </Card>

    <Skeleton v-if="table.loading.value && !table.items.value.length" :lines="5" height="3rem" />
    <p v-else-if="table.error.value" class="err" role="alert">{{ table.error.value }} <Button size="s" :icon="RefreshCw" @click="table.reload()">{{ t('common.retry') }}</Button></p>
    <Card v-else-if="!table.items.value.length"><EmptyState :icon="DatabaseBackup" :title="t('backups.empty')" :text="t('backups.empty_hint')"><Button v-if="manage" variant="primary" :icon="Plus" @click="creating = true">{{ t('backups.create') }}</Button></EmptyState></Card>
    <Card v-else flush>
      <ol class="tl" :aria-label="t('backups.timeline')">
        <li v-for="b in table.items.value" :key="b.id" class="pt" :class="`r-${b.restoreTestResult ?? 'none'}`">
          <span class="dot" aria-hidden="true"><component :is="b.restoreTestResult === 'passed' ? ShieldCheck : b.restoreTestResult === 'failed' ? ShieldAlert : History" :size="14" /></span>
          <div class="body">
            <div class="row head">
              <strong>{{ formatDate(b.createdAt) }}</strong>
              <Badge>{{ t(`backups.kind_${b.kind}`) }}</Badge>
              <StatusBadge kind="backup" :value="b.status" />
              <Badge v-if="b.restoreTestResult === 'passed'" tone="ok" :icon="ShieldCheck">{{ t('backups.verified_on', { date: formatDate(b.restoreTestedAt, 'short') }) }}</Badge>
              <Badge v-else-if="b.restoreTestResult === 'failed'" tone="danger" :icon="ShieldAlert">{{ t('backups.test_failed') }}</Badge>
              <Badge v-else-if="b.status === 'ready'" tone="warn">{{ t('backups.not_verified') }}</Badge>
            </div>
            <p class="small muted meta">{{ b.label }} · {{ formatBytes(b.sizeBytes) }}</p>
            <div v-if="manage && b.status === 'ready'" class="row acts">
              <Button size="s" :icon="History" @click="restore(b)">{{ t('backups.restore') }}</Button>
              <Button size="s" variant="ghost" :icon="FlaskConical" @click="test(b)">{{ t('backups.test') }}</Button>
              <Button size="s" variant="ghost" :icon="Download" :busy="downloading === b.id" @click="download(b)">{{ t('backups.download') }}</Button>
              <Button size="s" variant="ghost" :icon="Trash2" @click="remove(b)">{{ t('common.delete') }}</Button>
            </div>
          </div>
        </li>
      </ol>
      <Pagination :page="table.page.value" :per-page="table.perPage.value" :total="table.total.value" @update:page="table.setPage" />
    </Card>
    <BackupRestoreWizard v-if="restoring" :backup-id="restoring" @close="restoring = null" @done="table.reload()" />
    <BackupPoliciesPanel v-if="can('backup.read') && (subscriptionId || environmentId)" :subscription-id="subscriptionId" :environment-id="environmentId" />
    <BackupCreateDialog v-if="creating" :subscription-id="subscriptionId" :project-id="projectId" :simple="simple" @close="creating = false" @started="created" />
    <p v-if="table.items.value.length && !verifiedCount" class="warnline"><ShieldAlert :size="16" aria-hidden="true" /> {{ t('backups.none_verified') }}</p>
  </div>
</template>

<style scoped>
.note { display: flex; gap: var(--sp-2); align-items: center; margin: 0; max-width: 40rem; }
.flt { min-width: 9rem; }
.tl { list-style: none; margin: 0; padding: var(--sp-4) var(--sp-5); display: grid; gap: 0; }
.pt { position: relative; display: grid; grid-template-columns: 1.75rem 1fr; gap: var(--sp-3); padding-bottom: var(--sp-4); }
.pt::before { content: ''; position: absolute; left: 0.8rem; top: 1.6rem; bottom: 0; width: 2px; background: var(--border); }
.pt:last-child::before { display: none; }
.dot { width: 1.6rem; height: 1.6rem; border-radius: 50%; display: grid; place-items: center; background: var(--surface-3); color: var(--text-2); border: 2px solid var(--surface); z-index: 1; }
.r-passed .dot { background: color-mix(in srgb, var(--ok) 18%, var(--surface)); color: var(--ok); }
.r-failed .dot { background: color-mix(in srgb, var(--danger) 18%, var(--surface)); color: var(--danger); }
.head { gap: var(--sp-2); }
.meta { margin: 0.1rem 0 var(--sp-2); }
.acts { gap: var(--sp-2); }
.warnline { display: flex; gap: var(--sp-2); align-items: center; color: var(--warn); margin: 0; font-weight: 600; }
</style>
