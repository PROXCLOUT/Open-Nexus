<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Check, Wrench, Flame, ListChecks, ClipboardCheck, ShieldCheck, Eye } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import EvidenceList from '@/components/domain/EvidenceList.vue'
import SecuritySeverity from '@/components/domain/SecuritySeverity.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import { recommendedActionText, tx } from './util'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data: f, loading, error, reload } = useLoad(() => unwrap(api.GET('/security/findings/{findingId}', { params: { path: { findingId: props.id } } })))
useCrumbTitle(computed(() => (f.value ? tx(f.value.titleKey, f.value.params ?? {}, simple.value, f.value.titleKey) : undefined)))
const manage = computed(() => can('security.manage'))
const open = computed(() => f.value?.status !== 'resolved')

const steps = computed(() => [
  { id: 'pick', label: t('security.remediate.step_pick'), icon: ListChecks },
  { id: 'plan', label: t('security.remediate.step_plan'), icon: Eye },
  { id: 'confirm', label: t('security.remediate.step_confirm'), icon: ClipboardCheck },
  { id: 'done', label: t('security.remediate.step_done'), icon: ShieldCheck },
])

function remediate(a: { id: string; key: string; params?: Record<string, unknown>; destructive: boolean }) {
  const finding = f.value
  if (!finding) return
  confirmPlan({
    title: recommendedActionText(a as never, simple.value),
    request: (confirm) => api.POST('/security/findings/{findingId}/remediate', { params: { path: { findingId: finding.id } }, body: { confirm, actionId: a.id } }),
    onDone: () => { push(t('security.remediate.done')); void reload() },
  })
}

type Mode = 'ack' | 'resolve'
const mode = ref<Mode | null>(null)
const note = ref('')
const busy = ref(false)
const formError = ref('')
function openDialog(m: Mode) { mode.value = m; note.value = ''; formError.value = '' }
async function submit() {
  if (!f.value || !mode.value) return
  busy.value = true
  formError.value = ''
  try {
    const params = { path: { findingId: f.value.id } }
    if (mode.value === 'ack') await unwrap(api.POST('/security/findings/{findingId}/acknowledge', { params, body: { note: note.value || undefined } }))
    else await unwrap(api.POST('/security/findings/{findingId}/resolve', { params, body: { note: note.value } }))
    push(t(mode.value === 'ack' ? 'security.finding.acknowledged' : 'security.finding.resolved'))
    mode.value = null
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!f" :lines="6" @retry="reload">
    <template v-if="f">
      <PageHeader :title="tx(f.titleKey, f.params ?? {}, simple, f.titleKey)">
        <template #status>
          <SecuritySeverity :severity="f.severity" />
          <StatusBadge kind="finding" :value="f.status" />
          <Badge v-if="f.exploited" tone="danger" :icon="Flame">{{ t('security.findings.exploited') }}</Badge>
        </template>
        <Button v-if="manage && f.status === 'open'" :icon="Check" @click="openDialog('ack')">{{ t('security.finding.acknowledge') }}</Button>
        <Button v-if="manage && open" variant="primary" :icon="Check" @click="openDialog('resolve')">{{ t('security.finding.resolve') }}</Button>
      </PageHeader>

      <div class="layout-side">
        <div class="stack">
          <Card :title="t('security.finding.what')">
            <p>{{ tx(f.whatHappened.key, f.whatHappened.params ?? {}, simple, f.whatHappened.key) }}</p>
          </Card>

          <Card v-if="f.recommendedActions.length && manage && open" :title="t('security.finding.actions')">
            <StepIntro :what="t('security.remediate.what')" :next="t('security.remediate.next')" />
            <HowItWorks class="how" :steps="steps" current="pick" :label="t('security.remediate.title')" />
            <ul class="plain acts">
              <li v-for="a in f.recommendedActions" :key="a.id">
                <span>{{ recommendedActionText(a, simple) }}</span>
                <Button :variant="a.destructive ? 'danger' : 'primary'" :icon="Wrench" size="s" @click="remediate(a)">{{ t('security.remediate.start') }}</Button>
              </li>
            </ul>
          </Card>

          <Card v-if="f.evidence?.length && !simple" :title="t('security.finding.evidence')">
            <EvidenceList :items="f.evidence ?? []" :label="t('security.finding.evidence')" />
          </Card>
        </div>

        <Card :title="t('security.finding.facts')">
          <dl class="facts">
            <div><dt>{{ t('security.findings.layer') }}</dt><dd>{{ t(`security.layer.${f.layer}`) }}</dd></div>
            <div v-if="f.ruleId"><dt>{{ t('security.finding.rule') }}</dt><dd><code>{{ f.ruleId }}</code></dd></div>
            <div v-if="f.owner"><dt>{{ t('security.finding.owner') }}</dt><dd>{{ f.owner.label ?? f.owner.id }}</dd></div>
            <div><dt>{{ t('security.findings.due') }}</dt><dd>{{ formatDate(f.dueAt) }}</dd></div>
            <div><dt>{{ t('security.finding.first_seen') }}</dt><dd>{{ formatDate(f.firstSeenAt) }}</dd></div>
            <div><dt>{{ t('security.findings.last_seen') }}</dt><dd>{{ formatDate(f.lastSeenAt) }}</dd></div>
            <div v-if="f.occurrences > 1"><dt>{{ t('security.finding.occurrences') }}</dt><dd>{{ f.occurrences }}</dd></div>
            <div v-if="f.quarantineId"><dt>{{ t('security.tab.quarantines') }}</dt><dd><RouterLink :to="`/security/quarantines/${f.quarantineId}`">{{ t('security.finding.open_quarantine') }}</RouterLink></dd></div>
            <div v-if="f.resolvedAt"><dt>{{ t('security.finding.resolved_at') }}</dt><dd>{{ formatDate(f.resolvedAt) }} ({{ f.resolution ? t(`security.finding.resolution.${f.resolution}`) : '' }})</dd></div>
          </dl>
        </Card>
      </div>

      <FormDialog
        v-if="mode" :title="t(mode === 'ack' ? 'security.finding.acknowledge' : 'security.finding.resolve')" :busy="busy" :error="formError"
        :submit-label="t(mode === 'ack' ? 'security.finding.acknowledge' : 'security.finding.resolve')" @close="mode = null" @submit="submit"
      >
        <StepIntro :what="t(mode === 'ack' ? 'security.finding.ack_what' : 'security.finding.resolve_what')" />
        <TextField
          v-model="note" multiline :rows="3" :required="mode === 'resolve'" :label="t('security.finding.note')" :hint="t('security.finding.note_hint')"
          :help="t('security.finding.note_help')" :example="t('security.finding.note_example')"
        />
      </FormDialog>
    </template>
  </LoadState>
</template>

<style scoped>
.acts { display: grid; gap: var(--sp-2); margin-top: var(--sp-3); }
.acts li { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); flex-wrap: wrap; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.how { margin-top: var(--sp-3); }
p { margin: 0; }
</style>
