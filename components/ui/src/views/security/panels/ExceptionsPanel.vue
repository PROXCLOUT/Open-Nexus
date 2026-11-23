<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldOff, Plus, Undo2 } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'
import { tx } from '../util'

/** Loosening a rule is only possible as a time-limited, justified exception (max. 90 days); reauth is requested automatically. */
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ status: 'active' })
const table = useTable<S['PolicyException']>((p) => unwrap(api.GET('/system/policy-exceptions', { params: { query: query(p) } })), { sort: '-createdAt', filters })
const columns = computed(() => [
  { key: 'ruleId', label: t('security.rules.rule') },
  { key: 'scope', label: t('security.exceptions.scope') },
  { key: 'reason', label: t('security.exceptions.reason'), hideSmall: true },
  { key: 'owner', label: t('security.exceptions.owner'), hideSmall: true },
  { key: 'expiresAt', label: t('security.exceptions.expires'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

const { data: rules } = useLoad(() => unwrap(api.GET('/security/rules', { params: { query: query({ perPage: 100 }) } })).then((r) => r.items.filter((x) => x.exceptionAllowed)))
const creating = ref(false)
const form = reactive({ ruleId: '', scopeType: 'server', scopeId: '', reason: '', owner: '', expiresAt: '' })
const today = () => new Date().toISOString().slice(0, 10)
const maxDate = () => new Date(Date.now() + 90 * 86_400_000).toISOString().slice(0, 10)
const reasonOk = computed(() => form.reason.trim().length >= 20)
function openCreate() { Object.assign(form, { ruleId: rules.value?.[0]?.id ?? '', scopeType: 'server', scopeId: '', reason: '', owner: '', expiresAt: new Date(Date.now() + 30 * 86_400_000).toISOString().slice(0, 10) }); creating.value = true }

function create() {
  creating.value = false
  confirmPlan({
    title: t('security.exceptions.create_title'),
    request: (confirm) => api.POST('/system/policy-exceptions', {
      body: {
        confirm, ruleId: form.ruleId, reason: form.reason.trim(), expiresAt: new Date(`${form.expiresAt}T23:59:59`).toISOString(),
        scope: { type: form.scopeType as S['ExceptionScopeType'], id: form.scopeType === 'server' ? null : form.scopeId },
        ownerUserId: form.owner || undefined,
      },
    }),
    onDone: () => { push(t('security.exceptions.created')); void table.reload() },
  })
}
function revoke(e: S['PolicyException']) {
  confirmPlan({
    title: t('security.exceptions.revoke_title'),
    request: (confirm) => api.DELETE('/system/policy-exceptions/{exceptionId}', { params: { path: { exceptionId: e.id } }, body: { confirm } }),
    onDone: () => { push(t('security.exceptions.revoked')); void table.reload() },
  })
}
</script>

<template>
  <ListView :table="table" :columns="columns" :row-key="(e) => e.id" :caption="t('security.tab.exceptions')" :empty-title="t('security.exceptions.empty')" :empty-text="t('security.exceptions.empty_hint')" :empty-icon="ShieldOff" :filtered="filters.status !== 'active'">
    <template #filters>
      <SelectField v-model="filters.status" :label="t('common.status')" :options="['active', 'expired', 'revoked'].map((v) => ({ value: v, label: t(`status.common.${v}`) }))" :empty="t('common.all')" />
    </template>
    <template #actions><Button variant="primary" :icon="Plus" @click="openCreate">{{ t('security.exceptions.create') }}</Button></template>
    <template #empty-action><Button variant="primary" :icon="Plus" @click="openCreate">{{ t('security.exceptions.create') }}</Button></template>
    <template #cell-ruleId="{ row }"><div class="stack-s"><strong>{{ tx(`security.rule.${row.ruleId}.title`, {}, false, row.ruleId) }}</strong><code class="small faint">{{ row.ruleId }}</code></div></template>
    <template #cell-scope="{ row }">{{ t(`security.exceptions.scope_${row.scope.type}`) }}<span v-if="row.scope.name || row.scope.id" class="muted"> · {{ row.scope.name ?? row.scope.id }}</span></template>
    <template #cell-reason="{ row }"><span class="small">{{ row.reason }}</span></template>
    <template #cell-owner="{ row }">{{ row.owner.email }}</template>
    <template #cell-expiresAt="{ row }">{{ formatDate(row.expiresAt) }}</template>
    <template #cell-status="{ row }"><StatusBadge kind="exception" :value="row.status" /></template>
    <template #cell-actions="{ row }"><Button v-if="row.status === 'active'" size="s" variant="ghost" :icon="Undo2" @click="revoke(row)">{{ t('security.exceptions.revoke') }}</Button></template>
  </ListView>

  <FormDialog v-if="creating" :title="t('security.exceptions.create')" :disabled="!reasonOk || !form.ruleId" :submit-label="t('security.exceptions.review')" @close="creating = false" @submit="create">
    <StepIntro :what="t('security.exceptions.what')" :next="t('security.exceptions.next')" />
    <SelectField
      v-model="form.ruleId" required :label="t('security.rules.rule')" :hint="t('security.exceptions.rule_hint')" :help="t('security.exceptions.rule_help')" :example="t('security.exceptions.rule_example')"
      :options="(rules ?? []).map((r) => ({ value: r.id, label: tx(r.titleKey, {}, false, r.id) }))"
    />
    <SelectField
      v-model="form.scopeType" :label="t('security.exceptions.scope')" :hint="t('security.exceptions.scope_hint')" :help="t('security.exceptions.scope_help')" :example="t('security.exceptions.scope_example')"
      :options="['server', 'node', 'subscription', 'project', 'environment'].map((v) => ({ value: v, label: t(`security.exceptions.scope_${v}`) }))"
    />
    <TextField
      v-if="form.scopeType !== 'server'" v-model="form.scopeId" required mono :label="t('security.rules.scope_id')" :hint="t('security.rules.scope_id_hint')" :help="t('security.rules.scope_id_help')" :example="t('security.rules.scope_id_example')"
    />
    <TextField
      v-model="form.reason" multiline :rows="3" required :label="t('security.exceptions.reason')" :hint="t('security.exceptions.reason_hint')" :help="t('security.exceptions.reason_help')"
      :example="t('security.exceptions.reason_example')" :error="form.reason && !reasonOk ? t('security.exceptions.reason_short') : undefined"
    />
    <TextField v-model="form.owner" mono :label="t('security.exceptions.owner')" :hint="t('security.exceptions.owner_hint')" :help="t('security.exceptions.owner_help')" :example="t('security.exceptions.owner_example')" />
    <TextField
      v-model="form.expiresAt" type="date" required :label="t('security.exceptions.expires')" :hint="t('security.exceptions.expires_hint', { max: maxDate(), today: today() })"
      :help="t('security.exceptions.expires_help')" :example="t('security.exceptions.expires_example')"
    />
  </FormDialog>
</template>
