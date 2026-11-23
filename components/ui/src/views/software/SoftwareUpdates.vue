<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download, ShieldAlert, TriangleAlert, Pin, CheckCircle2, Hourglass, PackageCheck } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import LoadState from '@/components/domain/LoadState.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import Card from '@/components/ui/Card.vue'
import SelectField from '@/components/ui/SelectField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import SoftwareApplyDialog from './SoftwareApplyDialog.vue'
import type { S } from '@/api/types'

type Update = S['SoftwareUpdate']

/**
 * Updates the person may apply or watch. Operators and developers see versions, level and notes; everyone else sees one plain sentence
 * per update (`summaryKey.simple`). Selecting updates leads to the plan dialog (nothing is applied before confirmation).
 * Optional scope filters let other pages embed the list for one subscription, project or service.
 */
const props = defineProps<{ subscriptionId?: string; projectId?: string; serviceId?: string }>()
const { t, te, locale } = useI18n()
const { simple, can } = useAuth()
const { push } = useToasts()

const filters = ref<Record<string, string>>({ kind: '', security: '', breaking: '' })
const scope = computed(() => ({ ...(props.subscriptionId ? { subscriptionId: props.subscriptionId } : {}), ...(props.projectId ? { projectId: props.projectId } : {}), ...(props.serviceId ? { serviceId: props.serviceId } : {}) }))
const table = useTable<Update>((p) => unwrap(api.GET('/software/updates', { params: { query: query({ ...p, ...scope.value }) } })), { sort: '-security', perPage: 25, filters })

const key = (u: Update) => `${u.targetId}|${u.toVersion}`
const selected = ref<Record<string, Update>>({})
const chosen = computed(() => Object.values(selected.value))
const applicableRows = computed(() => table.items.value.filter((u) => u.applicable))
const allOnPage = computed(() => applicableRows.value.length > 0 && applicableRows.value.every((u) => key(u) in selected.value))
function toggle(u: Update, on: boolean) {
  const next = { ...selected.value }
  if (on) next[key(u)] = u
  else delete next[key(u)]
  selected.value = next
}
function togglePage(on: boolean) { for (const u of applicableRows.value) toggle(u, on) }

const dialog = ref<Update[] | null>(null)
function done() { push(t('software.apply.started')); selected.value = {}; void table.reload() }

const kinds = ['platform', 'runtime', 'extension', 'template', 'database', 'app_package']
const columns = computed(() => [
  { key: 'select', label: t('software.col.select'), width: '3rem' },
  { key: 'name', label: t('software.col.name'), sortable: true },
  { key: 'componentKind', label: t('software.col.kind'), hideSmall: true },
  { key: 'version', label: t('software.col.version') },
  { key: 'flags', label: t('software.col.flags') },
  { key: 'eolDate', label: t('software.col.eol'), sortable: true, hideSmall: true },
  { key: 'act', label: t('software.col.action'), align: 'end' as const },
])

const summary = (u: Update) => {
  const base = u.summaryKey ?? (u.security ? 'software.summary.security_fix' : u.breaking ? 'software.summary.breaking' : 'software.summary.new_version')
  const params = { name: u.name, to: u.toVersion, from: u.fromVersion }
  if (simple.value && te(`${base}.simple`)) return t(`${base}.simple`, params)
  return te(base) ? t(base, params) : t('software.summary.new_version.simple', params)
}
const notes = (u: Update) => (u.notes ? (u.notes[locale.value] ?? u.notes.en ?? u.notes.de ?? '') : '')
const eolTone = (d?: string | null) => (d && Date.parse(d) < Date.now() ? 'danger' : 'warn')
const manage = computed(() => can('software.update') || can('system.update'))
</script>

<template>
  <div class="root">
    <StepIntro :what="simple ? t('software.intro.what.simple') : t('software.intro.what')" :next="simple ? t('software.intro.next.simple') : t('software.intro.next')" />
    <HowItWorks
      v-if="!simple"
      :steps="[{ id: 'pick', label: t('software.flow.pick') }, { id: 'plan', label: t('software.flow.plan') }, { id: 'trial', label: t('software.flow.trial') }, { id: 'apply', label: t('software.flow.apply') }]"
      :label="t('software.flow.label')" current="pick"
    />

    <template v-if="simple">
      <LoadState :loading="table.loading.value" :error="table.error.value" :ready="!table.loading.value" :lines="3" @retry="table.reload()">
        <EmptyState v-if="!table.items.value.length" :icon="CheckCircle2" :title="t('software.empty.simple')" :text="t('software.empty_hint.simple')" />
        <ul v-else class="cards plain">
          <li v-for="u in table.items.value" :key="key(u)">
            <Card>
              <div class="crow">
                <PackageCheck :size="20" aria-hidden="true" class="ic" />
                <div class="grow">
                  <strong>{{ u.name }}</strong>
                  <p class="sentence">{{ summary(u) }}</p>
                  <p v-if="u.downtime && u.downtime !== 'none'" class="small muted">{{ t(`software.downtime.${u.downtime}.simple`) }}</p>
                  <p v-if="u.eolDate" class="small warn"><Hourglass :size="13" aria-hidden="true" /> {{ t('software.eol_note.simple', { date: formatDate(u.eolDate, 'short') }) }}</p>
                </div>
                <Button v-if="u.applicable" variant="primary" :icon="Download" @click="dialog = [u]">{{ t('software.update_now.simple') }}</Button>
                <Badge v-else :icon="Pin">{{ t('software.not_applicable.simple') }}</Badge>
              </div>
            </Card>
          </li>
        </ul>
      </LoadState>
    </template>

    <ListView
      v-else :table="table" :columns="columns" :row-key="key" :caption="t('software.title')" :empty-title="t('software.empty')" :empty-text="t('software.empty_hint')" :empty-icon="CheckCircle2"
      :filtered="!!filters.kind || !!filters.security || !!filters.breaking"
    >
      <template #filters>
        <SelectField v-model="filters.kind" :label="t('software.filter.kind')" :empty="t('common.all')" :options="kinds.map((k) => ({ value: k, label: t(`software.kind.${k}`) }))" />
        <SelectField v-model="filters.security" :label="t('software.filter.security')" :empty="t('common.all')" :options="[{ value: 'true', label: t('software.filter.only_security') }]" />
        <SelectField v-model="filters.breaking" :label="t('software.filter.breaking')" :empty="t('common.all')" :options="[{ value: 'true', label: t('software.filter.only_breaking') }, { value: 'false', label: t('software.filter.no_breaking') }]" />
      </template>
      <template #actions>
        <label v-if="manage && applicableRows.length" class="all"><input type="checkbox" :checked="allOnPage" @change="togglePage(($event.target as HTMLInputElement).checked)" /> {{ t('software.select_page') }}</label>
        <Button v-if="manage" variant="primary" :icon="Download" :disabled="!chosen.length" @click="dialog = chosen">{{ t('software.plan_selected', { count: chosen.length }) }}</Button>
      </template>
      <template #cell-select="{ row }">
        <input type="checkbox" :checked="key(row) in selected" :disabled="!row.applicable || !manage" :aria-label="t('software.select_one', { name: row.name })" @change="toggle(row, ($event.target as HTMLInputElement).checked)" />
      </template>
      <template #cell-name="{ row }">
        <strong>{{ row.name }}</strong>
        <p v-if="row.summaryKey" class="small muted nomargin">{{ summary(row) }}</p>
        <p v-if="notes(row)" class="small muted nomargin notes">{{ notes(row) }}</p>
      </template>
      <template #cell-componentKind="{ row }">{{ t(`software.kind.${row.componentKind}`) }}</template>
      <template #cell-version="{ row }"><span class="mono">{{ row.fromVersion }} → {{ row.toVersion }}</span> <Badge>{{ t(`software.level.${row.level}`) }}</Badge></template>
      <template #cell-flags="{ row }">
        <span class="flags">
          <Badge v-if="row.security" tone="danger" :icon="ShieldAlert">{{ t('software.flag.security') }}</Badge>
          <Badge v-if="row.breaking" tone="warn" :icon="TriangleAlert">{{ t('software.flag.breaking') }}</Badge>
          <Badge v-if="row.pinned" :icon="Pin">{{ t('software.flag.pinned') }}</Badge>
          <Badge v-if="row.autoEligible" tone="info">{{ t('software.flag.auto') }}</Badge>
          <Badge v-if="row.requiresOperator" tone="neutral">{{ t('software.flag.operator') }}</Badge>
        </span>
      </template>
      <template #cell-eolDate="{ row }"><Badge v-if="row.eolDate" :tone="eolTone(row.eolDate)" :icon="Hourglass">{{ formatDate(row.eolDate, 'short') }}</Badge><template v-else>–</template></template>
      <template #cell-act="{ row }"><Button v-if="row.applicable && manage" size="s" @click="dialog = [row]">{{ t('software.update_one') }}</Button></template>
    </ListView>

    <SoftwareApplyDialog v-if="dialog" :updates="dialog" @close="dialog = null" @done="done" />
  </div>
</template>

<style scoped>
.cards { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--sp-3); min-width: 0; }
.cards li { min-width: 0; }
.root { display: grid; grid-template-columns: minmax(0, 1fr); gap: var(--sp-4); }
.crow { display: flex; gap: var(--sp-3); align-items: flex-start; flex-wrap: wrap; }
.crow .grow { flex: 1 1 14rem; }
.sentence { overflow-wrap: anywhere; }
@media (max-width: 599px) { .crow > :deep(.btn) { width: 100%; } }
.grow { flex: 1; min-width: 0; }
.ic { color: var(--accent); flex: none; }
.sentence { margin: var(--sp-1) 0 0; font-size: var(--fs); }
.warn { color: var(--warn); display: flex; gap: var(--sp-1); align-items: center; }
.nomargin { margin: 0; }
.notes { max-width: 32rem; white-space: pre-line; }
.flags { display: flex; gap: var(--sp-1); flex-wrap: wrap; }
.all { display: inline-flex; gap: var(--sp-2); align-items: center; min-height: var(--control-h); }
</style>
