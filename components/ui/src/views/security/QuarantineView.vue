<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { LockOpen, Check, X } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { useDialogs } from '@/composables/useDialogs'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Switch from '@/components/ui/Switch.vue'
import EvidencePanel from './panels/EvidencePanel.vue'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data: q, loading, error, reload } = useLoad(() => unwrap(api.GET('/security/quarantines/{quarantineId}', { params: { path: { quarantineId: props.id } } })))
usePolling(reload, 10_000)
useCrumbTitle(computed(() => q.value?.scope.name ?? q.value?.scope.id))

const ORDER = ['network_cut', 'maintenance_page', 'frozen', 'evidence_filesystem', 'evidence_memory', 'sessions_revoked', 'secrets_marked', 'finding_created', 'restore_started', 'compare_done', 'approved', 'released']
const steps = computed<HowStep[]>(() => {
  const done = new Map((q.value?.timeline ?? []).map((s) => [s.key.replace(/^quarantine\.step\./, ''), s]))
  let currentSet = false
  return ORDER.map((id) => {
    const hit = done.get(id)
    let state: HowStep['state'] = hit ? (hit.ok ? 'done' : 'failed') : 'todo'
    if (!hit && !currentSet && q.value?.status !== 'released') { state = 'current'; currentSet = true }
    return { id, label: t(`quarantine.step.${id}`), state, hint: hit ? formatDate(hit.at) : undefined }
  })
})
const canStartRelease = computed(() => can('security.quarantine.release') && (q.value?.status === 'active' || q.value?.status === 'failed'))
const canDecide = computed(() => can('security.quarantine.release') && q.value?.status === 'awaiting_approval')

const releasing = ref(false)
const form = reactive({ backupId: '', inPlace: false, comment: '' })
function release() {
  const quarantine = q.value
  if (!quarantine) return
  releasing.value = false
  const body = (confirm: boolean) => ({ confirm, inPlace: form.inPlace, backupId: form.inPlace ? undefined : form.backupId, comment: form.comment || undefined })
  const sid = quarantine.scope.id
  confirmPlan({
    title: t('quarantine.release_title'),
    request: (confirm) => quarantine.scope.type === 'project'
      ? api.POST('/projects/{projectId}/quarantine/release', { params: { path: { projectId: sid } }, body: body(confirm) })
      : quarantine.scope.type === 'subscription'
        ? api.POST('/subscriptions/{subscriptionId}/quarantine/release', { params: { path: { subscriptionId: sid } }, body: body(confirm) })
        : api.POST('/system/nodes/{nodeId}/quarantine/release', { params: { path: { nodeId: sid } }, body: body(confirm) }),
    onDone: () => { push(t('quarantine.release_started')); void reload() },
  })
}

const deciding = ref<boolean | null>(null)
const comment = ref('')
const busy = ref(false)
const formError = ref('')
async function decide() {
  if (deciding.value === null) return
  busy.value = true
  formError.value = ''
  try {
    await unwrap(api.POST('/security/quarantines/{quarantineId}/decision', { params: { path: { quarantineId: props.id } }, body: { approve: deciding.value, comment: comment.value || undefined } }))
    push(t(deciding.value ? 'quarantine.approved_toast' : 'quarantine.rejected_toast'))
    deciding.value = null
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!q" :lines="6" @retry="reload">
    <template v-if="q">
      <PageHeader :title="t('quarantine.title', { name: q.scope.name ?? q.scope.id })" :subtitle="q.reason">
        <template #status><StatusBadge kind="quarantine" :value="q.status" /></template>
        <Button v-if="canStartRelease" variant="primary" :icon="LockOpen" @click="releasing = true">{{ t('quarantine.request_release') }}</Button>
        <Button v-if="canDecide" variant="danger" :icon="X" @click="deciding = false; comment = ''">{{ t('quarantine.reject') }}</Button>
        <Button v-if="canDecide" variant="primary" :icon="Check" @click="deciding = true; comment = ''">{{ t('quarantine.approve') }}</Button>
      </PageHeader>

      <div class="layout-side">
        <div class="stack">
          <Card :title="t('quarantine.timeline')">
            <StepIntro :what="t('quarantine.what')" :next="t('quarantine.next')" />
            <HowItWorks class="how" :steps="steps" :label="t('quarantine.timeline')" vertical />
          </Card>

          <Card v-if="q.release" :title="t('quarantine.release_card')">
            <dl class="facts">
              <div><dt>{{ t('quarantine.requested_by') }}</dt><dd>{{ q.release.requestedBy }} · {{ formatDate(q.release.requestedAt) }}</dd></div>
              <div><dt>{{ t('quarantine.mode') }}</dt><dd>{{ q.release.inPlace ? t('quarantine.in_place') : t('quarantine.clean_restore') }}</dd></div>
              <div v-if="q.release.backupId"><dt>{{ t('quarantine.backup') }}</dt><dd><code>{{ q.release.backupId }}</code></dd></div>
              <div v-if="q.release.comparison">
                <dt>{{ t('quarantine.compare') }}</dt>
                <dd>{{ t('quarantine.compare_counts', { added: q.release.comparison.added ?? 0, removed: q.release.comparison.removed ?? 0, modified: q.release.comparison.modified ?? 0 }) }}<template v-if="q.release.comparison.truncated"> {{ t('quarantine.compare_truncated') }}</template></dd>
              </div>
              <div v-if="q.release.decidedAt"><dt>{{ t('quarantine.decided_by') }}</dt><dd>{{ q.release.decidedBy }} · {{ formatDate(q.release.decidedAt) }} · {{ q.release.approved ? t('quarantine.approved') : t('quarantine.rejected') }}</dd></div>
            </dl>
          </Card>

          <Card :title="t('security.tab.evidence')" flush><EvidencePanel :quarantine-id="q.id" /></Card>
        </div>
        <Card :title="t('security.finding.facts')">
          <dl class="facts">
            <div><dt>{{ t('security.quarantine.scope') }}</dt><dd>{{ t(`security.quarantine.scope_${q.scope.type}`) }}</dd></div>
            <div><dt>{{ t('security.quarantine.started') }}</dt><dd>{{ formatDate(q.startedAt) }}</dd></div>
            <div><dt>{{ t('quarantine.trigger') }}</dt><dd>{{ t(`quarantine.trigger_${q.trigger}`) }}</dd></div>
            <div v-if="q.ruleId"><dt>{{ t('security.finding.rule') }}</dt><dd><code>{{ q.ruleId }}</code></dd></div>
            <div v-if="q.findingId"><dt>{{ t('security.findings.what') }}</dt><dd><RouterLink :to="`/security/findings/${q.findingId}`">{{ t('security.overview.to_finding') }}</RouterLink></dd></div>
            <div><dt>{{ t('security.tab.evidence') }}</dt><dd>{{ q.evidenceCount ?? 0 }}</dd></div>
          </dl>
        </Card>
      </div>

      <FormDialog v-if="releasing" :title="t('quarantine.request_release')" :disabled="!form.inPlace && !form.backupId" :submit-label="t('security.quarantine.review')" @close="releasing = false" @submit="release">
        <StepIntro :what="t('quarantine.release_what')" :next="t('quarantine.release_next')" />
        <Switch v-model="form.inPlace" :label="t('quarantine.in_place')" :hint="t('quarantine.in_place_hint')" :help="t('quarantine.in_place_help')" :example="t('quarantine.in_place_example')" />
        <TextField
          v-if="!form.inPlace" v-model="form.backupId" required mono :label="t('quarantine.backup')" :hint="t('quarantine.backup_hint')" :help="t('quarantine.backup_help')" :example="t('quarantine.backup_example')"
        />
        <TextField v-model="form.comment" multiline :rows="2" :label="t('security.finding.note')" :hint="t('quarantine.comment_hint')" :help="t('quarantine.comment_help')" :example="t('quarantine.comment_example')" />
      </FormDialog>

      <FormDialog v-if="deciding !== null" :title="t(deciding ? 'quarantine.approve' : 'quarantine.reject')" :busy="busy" :error="formError" :submit-label="t(deciding ? 'quarantine.approve' : 'quarantine.reject')" @close="deciding = null" @submit="decide">
        <StepIntro :what="t('quarantine.decide_what')" :next="t('quarantine.decide_next')" />
        <TextField v-model="comment" multiline :rows="2" :label="t('security.finding.note')" :hint="t('quarantine.comment_hint')" :help="t('quarantine.comment_help')" :example="t('quarantine.comment_example')" />
      </FormDialog>
    </template>
  </LoadState>
</template>

<style scoped>
.how { margin-top: var(--sp-3); }
</style>
