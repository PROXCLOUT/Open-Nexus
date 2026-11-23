<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Siren, Plus, Network, Snowflake, Camera, KeyRound, FileSearch } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ status: '', scopeType: '' })
const table = useTable<S['Quarantine']>((p) => unwrap(api.GET('/security/quarantines', { params: { query: query(p) } })), { sort: '-startedAt', filters })
const columns = computed(() => [
  { key: 'scope', label: t('security.quarantine.scope') },
  { key: 'status', label: t('common.status') },
  { key: 'reason', label: t('security.quarantine.reason'), hideSmall: true },
  { key: 'startedAt', label: t('security.quarantine.started'), sortable: true },
  { key: 'evidenceCount', label: t('security.tab.evidence'), hideSmall: true },
])

const starting = ref(false)
const form = reactive({ type: 'project', id: '', reason: '', memory: true })
const reasonOk = computed(() => form.reason.trim().length >= 5)
const steps = computed(() => ['network_cut', 'frozen', 'evidence_filesystem', 'sessions_revoked', 'finding_created'].map((id, i) => ({
  id, label: t(`quarantine.step.${id}`), icon: [Network, Snowflake, Camera, KeyRound, FileSearch][i],
})))

function start() {
  const body = (confirm: boolean) => ({ confirm, reason: form.reason.trim(), evidence: { memory: form.memory } })
  const request = (confirm: boolean) => {
    if (form.type === 'project') return api.POST('/projects/{projectId}/quarantine', { params: { path: { projectId: form.id } }, body: body(confirm) })
    if (form.type === 'subscription') return api.POST('/subscriptions/{subscriptionId}/quarantine', { params: { path: { subscriptionId: form.id } }, body: body(confirm) })
    return api.POST('/system/nodes/{nodeId}/quarantine', { params: { path: { nodeId: form.id } }, body: body(confirm) })
  }
  starting.value = false
  confirmPlan({ title: t('security.quarantine.start_title'), request, onDone: () => { push(t('security.quarantine.started_toast')); void table.reload() } })
}
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(q) => q.id" :caption="t('security.tab.quarantines')" :empty-title="t('security.quarantine.empty')" :empty-text="t('security.quarantine.empty_hint')" :empty-icon="Siren" :filtered="!!filters.status || !!filters.scopeType">
    <template #filters>
      <SelectField v-model="filters.status" :label="t('common.status')" :options="['active', 'restoring', 'comparing', 'awaiting_approval', 'released', 'failed'].map((v) => ({ value: v, label: t(`status.quarantine.${v}`) }))" :empty="t('common.all')" />
      <SelectField v-model="filters.scopeType" :label="t('security.quarantine.scope')" :options="['project', 'subscription', 'node'].map((v) => ({ value: v, label: t(`security.quarantine.scope_${v}`) }))" :empty="t('common.all')" />
    </template>
    <template v-if="can('security.quarantine')" #actions><Button variant="danger" :icon="Plus" @click="starting = true">{{ t('security.quarantine.start') }}</Button></template>
    <template #cell-scope="{ row }">
      <RouterLink :to="`/security/quarantines/${row.id}`"><strong>{{ row.scope.name ?? row.scope.id }}</strong></RouterLink>
      <div class="small muted">{{ t(`security.quarantine.scope_${row.scope.type}`) }}</div>
    </template>
    <template #cell-status="{ row }"><StatusBadge kind="quarantine" :value="row.status" /></template>
    <template #cell-reason="{ row }"><span class="small">{{ row.reason }}</span></template>
    <template #cell-startedAt="{ row }">{{ formatDate(row.startedAt) }}</template>
  </ListView>

  <FormDialog v-if="starting" :title="t('security.quarantine.start')" :disabled="!form.id || !reasonOk" :submit-label="t('security.quarantine.review')" size="l" @close="starting = false" @submit="start">
    <StepIntro :what="t('security.quarantine.what')" :next="t('security.quarantine.next')" />
    <HowItWorks :steps="steps" :label="t('security.quarantine.how')" />
    <SelectField
      v-model="form.type" :label="t('security.quarantine.scope')" :hint="t('security.quarantine.scope_hint')" :help="t('security.quarantine.scope_help')" :example="t('security.quarantine.scope_example')"
      :options="['project', 'subscription', 'node'].map((v) => ({ value: v, label: t(`security.quarantine.scope_${v}`) }))"
    />
    <TextField v-model="form.id" required mono :label="t('security.rules.scope_id')" :hint="t('security.quarantine.id_hint')" :help="t('security.quarantine.id_help')" :example="t('security.quarantine.id_example')" />
    <TextField
      v-model="form.reason" multiline :rows="3" required :label="t('security.quarantine.reason')" :hint="t('security.quarantine.reason_hint')" :help="t('security.quarantine.reason_help')"
      :example="t('security.quarantine.reason_example')" :error="form.reason && !reasonOk ? t('security.quarantine.reason_short') : undefined"
    />
    <Switch v-model="form.memory" :label="t('security.quarantine.memory')" :hint="t('security.quarantine.memory_hint')" :help="t('security.quarantine.memory_help')" :example="t('security.quarantine.memory_example')" />
  </FormDialog>
</template>
