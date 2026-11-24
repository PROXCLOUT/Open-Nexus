<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, Plus, Power, PowerOff, Trash2 } from 'lucide-vue-next'
import { api, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import WafRuleEditor from './WafRuleEditor.vue'
import { RULE_TEMPLATE } from './wafUtils'
import type { S } from '@/api/types'

/** Own SecLang rules (operators only): list with status, editor dialog, activate/deactivate/delete. Nothing goes live without a plan. */
type Rule = S['WafCustomRule']
const { t } = useI18n()
const { can } = useAuth()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()
const manage = computed(() => can('waf.system.manage'))

const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<Rule>((p) => unwrap(api.GET('/system/waf/rules', { params: { query: { page: p.page, perPage: p.perPage, q: p.q, status: (p.status as Rule['status']) || undefined } } })), { filters })
const statusOptions = computed(() => (['draft', 'validated', 'active', 'inactive'] as const).map((s) => ({ value: s, label: t(`secwaf.status.${s}`) })))
const columns = computed(() => [
  { key: 'name', label: t('secwaf.col.name') },
  { key: 'status', label: t('secwaf.col.status') },
  { key: 'mode', label: t('secwaf.col.mode'), hideSmall: true },
  { key: 'scope', label: t('secwaf.col.scope'), hideSmall: true },
  { key: 'updatedAt', label: t('secwaf.col.updated'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const tone = (s: string) => (s === 'active' ? 'ok' : s === 'validated' ? 'info' : 'neutral')
const scopeText = (r: Rule) => {
  const sc = (r.scope ?? {}) as { type?: string; domainIds?: string[] }
  return sc.type === 'domain' ? t('secwaf.rules.scope_sites', { count: sc.domainIds?.length ?? 0 }) : t('secwaf.rules.scope.server')
}

const editing = ref<{ id?: string } | null>(null)
const changed = () => { void table.reload() }

function activate(r: Rule) {
  confirmPlan({
    title: t('secwaf.rules.activate_title', { name: r.name }),
    request: (confirm) => api.POST('/system/waf/rules/{wafRuleId}/activate', { params: { path: { wafRuleId: r.id } }, body: { confirm } }),
    onDone: () => { push(t('secwaf.rules.activated')); changed() },
  })
}
function deactivate(r: Rule) { void run(() => unwrap(api.POST('/system/waf/rules/{wafRuleId}/deactivate', { params: { path: { wafRuleId: r.id } } })), t('secwaf.rules.deactivated'), changed) }
function remove(r: Rule) {
  confirmPlan({
    title: t('secwaf.rules.delete_title', { name: r.name }),
    request: (confirm) => api.DELETE('/system/waf/rules/{wafRuleId}', { params: { path: { wafRuleId: r.id } }, body: { confirm } }),
    onDone: () => { push(t('secwaf.rules.deleted')); changed() },
  })
}
</script>

<template>
  <div class="stack">
    <Card :title="t('secwaf.rules.about_title')">
      <p>{{ t('secwaf.rules.about') }}</p>
      <ul class="facts">
        <li>{{ t('secwaf.rules.about_ids') }}</li>
        <li>{{ t('secwaf.rules.about_forbidden') }}</li>
        <li>{{ t('secwaf.rules.about_flow') }}</li>
      </ul>
      <HelpDisclosure :text="t('secwaf.rules.about_help')" />
      <CodeBlock :text="RULE_TEMPLATE" :label="t('secwaf.rules.example_label')" />
    </Card>

    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secwaf.rules.title')" :empty-title="t('secwaf.rules.empty')" :empty-text="t('secwaf.rules.empty_hint')" :filtered="!!filters.status">
      <template #filters><FilterChips v-model="filters.status" :options="statusOptions" :label="t('secwaf.col.status')" /></template>
      <template v-if="manage" #actions><Button variant="primary" :icon="Plus" @click="editing = {}">{{ t('secwaf.rules.new') }}</Button></template>
      <template v-if="manage" #empty-action><Button variant="primary" :icon="Plus" @click="editing = {}">{{ t('secwaf.rules.new') }}</Button></template>
      <template #cell-name="{ row }"><strong>{{ row.name }}</strong><span v-if="row.description" class="muted desc">{{ row.description }}</span></template>
      <template #cell-status="{ row }">
        <Badge :tone="tone(row.status)">{{ t(`secwaf.status.${row.status}`) }}</Badge>
        <Badge v-if="row.draftVersion && row.draftVersion !== row.activeVersion && row.status === 'active'" tone="warn">{{ t('secwaf.rules.newer_draft') }}</Badge>
      </template>
      <template #cell-mode="{ row }">{{ t(`secwaf.rules.mode.${row.mode}`) }}</template>
      <template #cell-scope="{ row }">{{ scopeText(row) }}</template>
      <template #cell-updatedAt="{ row }">{{ formatDate(row.updatedAt ?? row.createdAt, 'short') }}</template>
      <template #cell-actions="{ row }">
        <div class="row end">
          <Button size="s" variant="ghost" :icon="Pencil" @click="editing = { id: row.id }">{{ manage ? t('common.edit') : t('secwaf.rules.view') }}</Button>
          <template v-if="manage">
            <Button v-if="row.status === 'validated'" size="s" :icon="Power" @click="activate(row)">{{ t('secwaf.rules.activate') }}</Button>
            <Button v-if="row.status === 'active'" size="s" :icon="PowerOff" @click="deactivate(row)">{{ t('secwaf.rules.deactivate') }}</Button>
            <Button size="s" variant="ghost" :icon="Trash2" @click="remove(row)">{{ t('common.delete') }}</Button>
          </template>
        </div>
      </template>
    </ListView>

    <WafRuleEditor v-if="editing" :rule-id="editing.id" @close="editing = null" @changed="changed" />
  </div>
</template>

<style scoped>
.facts { margin: 0 0 var(--sp-3); padding-left: var(--sp-5); display: grid; gap: var(--sp-1); }
.desc { display: block; font-size: var(--fs-s); }
</style>
