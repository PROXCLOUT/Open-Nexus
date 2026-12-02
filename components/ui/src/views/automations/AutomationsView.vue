<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Workflow, Plus, Check, X, Inbox, LayoutTemplate } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import { allSubscriptions } from '@/api/lists'
import { triggerSummary, TRIGGER_ICONS } from './steps'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import LoadState from '@/components/domain/LoadState.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Switch from '@/components/ui/Switch.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

const { t, te } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()
const { push } = useToasts()

const allowed = computed(() => ['list', 'approvals', 'templates'])
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((x) => ({ id: x, label: t(`automations.tab.${x}`) })))

// List
const table = useTable<S['Automation']>((p) => unwrap(api.GET('/automations', { params: { query: query(p) } })), { sort: 'name' })
const columns = computed(() => [
  { key: 'name', label: t('automations.name'), sortable: true },
  { key: 'trigger', label: t('automations.trigger'), hideSmall: true },
  { key: 'enabled', label: t('automations.enabled'), sortable: true },
  { key: 'lastRun', label: t('automations.last_run'), hideSmall: true },
])
const triggerIcon = TRIGGER_ICONS
async function toggle(a: S['Automation'], enabled: boolean) {
  try {
    await unwrap(api.PATCH('/automations/{automationId}', { params: { path: { automationId: a.id } }, body: { enabled } }))
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') }
}

// Approvals inbox
const approvalStatus = ref<'pending' | 'approved' | 'rejected' | 'expired'>('pending')
const approvals = useLoad(async () => (await unwrap(api.GET('/approvals', { params: { query: query({ status: approvalStatus.value, perPage: 50, sort: '-requestedAt' }) } }))).items)
const deciding = ref<{ a: S['Approval']; approve: boolean } | null>(null)
const comment = ref('')
const decideError = ref('')
const decideBusy = ref(false)
async function decide() {
  const d = deciding.value
  if (!d) return
  decideBusy.value = true
  decideError.value = ''
  try {
    const params = { path: { approvalId: d.a.id } }
    const body = { comment: comment.value || undefined }
    if (d.approve) await unwrap(api.POST('/approvals/{approvalId}/approve', { params, body }))
    else await unwrap(api.POST('/approvals/{approvalId}/reject', { params, body }))
    push(d.approve ? t('automations.approved') : t('automations.rejected'))
    deciding.value = null
    comment.value = ''
    await approvals.reload()
  } catch (e) { decideError.value = errorMessage(e) } finally { decideBusy.value = false }
}

// Templates
const templates = useLoad(async () => (await unwrap(api.GET('/automations/templates', { params: { query: query({ perPage: 100 }) } }))).items)
const using = ref<S['AutomationTemplate'] | null>(null)
const scopeOptions = ref<Option[]>([])
const scope = ref('')
const tplName = ref('')
async function useTemplate(tpl: S['AutomationTemplate']) {
  const subs = await allSubscriptions().catch(() => [])
  scopeOptions.value = [...(tpl.scope === 'platform' && can('automation.platform') ? [{ value: '', label: t('automations.scope_platform') }] : []), ...(tpl.scope === 'subscription' ? subs.map((s) => ({ value: s.id, label: s.name })) : [])]
  scope.value = scopeOptions.value[0]?.value ?? ''
  tplName.value = te(tpl.nameKey) ? t(tpl.nameKey) : tpl.definition.name
  using.value = tpl
}
const createError = ref('')
async function createFromTemplate() {
  const tpl = using.value
  if (!tpl) return
  try {
    const created = await unwrap(api.POST('/automations', { body: { ...tpl.definition, name: tplName.value, enabled: false, subscriptionId: scope.value || null } }))
    using.value = null
    push(t('automations.created'))
    await router.push(`/automations/${created.id}`)
  } catch (e) { createError.value = errorMessage(e) }
}
</script>

<template>
  <PageHeader :title="t('automations.title')" :subtitle="simple ? t('automations.subtitle.simple') : t('automations.subtitle')">
    <Button v-if="can('automation.manage')" variant="primary" :icon="Plus" to="/automations/new">{{ t('automations.new') }}</Button>
  </PageHeader>
  <Tabs v-model="tab" :items="tabs.map((x) => (x.id === 'approvals' && approvalStatus === 'pending' && approvals.data.value?.length ? { ...x, badge: approvals.data.value.length } : x))" :label="t('automations.title')" />

  <ListView v-if="tab === 'list'" :table="table" :columns="columns" :row-key="(a) => a.id" :caption="t('automations.title')" :empty-title="t('automations.empty')" :empty-text="t('automations.empty_hint')" :empty-icon="Workflow">
    <template v-if="can('automation.manage')" #empty-action><Button variant="primary" :icon="Plus" to="/automations/new">{{ t('automations.new') }}</Button><Button to="/automations?tab=templates">{{ t('automations.from_template') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s"><RouterLink :to="`/automations/${row.id}`" class="entity-link">{{ row.name }}</RouterLink><span v-if="row.description" class="small muted">{{ row.description }}</span></div>
    </template>
    <template #cell-trigger="{ row }"><span class="row trig"><component :is="triggerIcon[row.trigger.type]" :size="14" aria-hidden="true" />{{ t(`automations.trigger_${row.trigger.type}`) }}<code v-if="triggerSummary(row.trigger)" class="small">{{ triggerSummary(row.trigger) }}</code></span></template>
    <template #cell-enabled="{ row }"><Switch :model-value="row.enabled" :label="row.enabled ? t('automations.on') : t('automations.off')" :disabled="!row.permissions.includes('automation.manage')" @update:model-value="toggle(row, $event)" /></template>
    <template #cell-lastRun="{ row }"><span v-if="row.lastRun?.status" class="row"><StatusBadge kind="run" :value="row.lastRun.status" /><span class="small muted">{{ formatDate(row.lastRun.startedAt, 'short') }}</span></span><span v-else class="muted">–</span></template>
  </ListView>

  <LoadState v-else-if="tab === 'approvals'" :loading="approvals.loading.value" :error="approvals.error.value" :ready="!!approvals.data.value" @retry="approvals.reload()">
    <SelectField :model-value="approvalStatus" :label="t('automations.approval_filter')" :hint="t('automations.approval_filter_hint')" :options="['pending', 'approved', 'rejected', 'expired'].map((x) => ({ value: x, label: t(`status.common.${x}`) }))" @update:model-value="approvalStatus = $event as typeof approvalStatus; approvals.reload()" />
    <EmptyState v-if="!approvals.data.value?.length" :icon="Inbox" :title="approvalStatus === 'pending' ? t('automations.no_approvals') : t('automations.no_decided')" :text="approvalStatus === 'pending' ? t('automations.no_approvals_hint') : t('automations.no_decided_hint')" />
    <ul v-else class="plain grid wide">
      <li v-for="a in approvals.data.value" :key="a.id">
        <Card :title="a.automationName">
          <p>{{ a.message }}</p>
          <PlanSteps v-if="a.plan" :plan="a.plan" />
          <p v-if="a.status === 'pending'" class="small muted">{{ t('automations.approval_expires', { date: formatDate(a.expiresAt) }) }}</p>
          <p v-else class="row small muted"><StatusBadge kind="approval" :value="a.status" /> {{ t('automations.decided_by', { who: a.decidedBy ?? '–', date: formatDate(a.decidedAt ?? a.expiresAt) }) }}<template v-if="a.comment"> · {{ a.comment }}</template></p>
          <div v-if="can('approval.decide') && a.status === 'pending'" class="row">
            <Button variant="primary" :icon="Check" @click="deciding = { a, approve: true }">{{ t('automations.approve') }}</Button>
            <Button :icon="X" @click="deciding = { a, approve: false }">{{ t('automations.reject') }}</Button>
            <Button variant="ghost" :to="`/automations/${a.automationId}/runs/${a.runId}`">{{ t('automations.show_run') }}</Button>
          </div>
        </Card>
      </li>
    </ul>
  </LoadState>

  <LoadState v-else :loading="templates.loading.value" :error="templates.error.value" :ready="!!templates.data.value" @retry="templates.reload()">
    <EmptyState v-if="!templates.data.value?.length" :icon="LayoutTemplate" :title="t('automations.no_templates')" />
    <ul v-else class="plain grid wide">
      <li v-for="tpl in templates.data.value" :key="tpl.id">
        <Card :title="te(tpl.nameKey) ? t(tpl.nameKey) : tpl.definition.name">
          <p class="muted">{{ te(tpl.descriptionKey) ? t(tpl.descriptionKey) : tpl.definition.description }}</p>
          <div class="row"><Badge>{{ t(`automations.template_scope_${tpl.scope}`) }}</Badge><Badge :icon="triggerIcon[tpl.definition.trigger.type]">{{ t(`automations.trigger_${tpl.definition.trigger.type}`) }}</Badge><Badge>{{ t('automations.n_steps', { count: tpl.definition.steps.length }) }}</Badge></div>
          <div v-if="can('automation.manage')" class="use"><Button variant="primary" @click="useTemplate(tpl)">{{ t('automations.use_template') }}</Button></div>
        </Card>
      </li>
    </ul>
  </LoadState>

  <FormDialog v-if="deciding" :title="deciding.approve ? t('automations.approve') : t('automations.reject')" :busy="decideBusy" :error="decideError" :submit-label="deciding.approve ? t('automations.approve') : t('automations.reject')" size="s" @close="deciding = null" @submit="decide">
    <p>{{ deciding.a.message }}</p>
    <TextField v-model="comment" :label="t('automations.comment')" :example="t('automations.comment_example')" multiline :rows="3" />
  </FormDialog>
  <FormDialog v-if="using" :title="t('automations.use_template')" :error="createError" :submit-label="t('automations.create')" size="s" :disabled="!scopeOptions.length" @close="using = null" @submit="createFromTemplate">
    <TextField v-model="tplName" :label="t('automations.name')" :example="t('automations.name_example')" required />
    <SelectField v-model="scope" :label="t('automations.scope')" :options="scopeOptions" required />
    <p v-if="!scopeOptions.length" class="muted small">{{ t('automations.no_scope') }}</p>
    <p class="small muted">{{ t('automations.template_disabled_note') }}</p>
  </FormDialog>
</template>

<style scoped>
.trig { gap: var(--sp-2); flex-wrap: nowrap; }
.use { margin-top: var(--sp-3); }
</style>
