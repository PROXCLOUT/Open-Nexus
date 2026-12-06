<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Pencil, Trash2, Eye, ShieldCheck, Lock, KeyRound, UserX, RotateCcw } from 'lucide-vue-next'
import { api, unwrap, errorMessage, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { useSelection } from '@/composables/useSelection'
import { operatorGuard, planOperatorBulk } from '@/utils/people'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import DataTable, { type Column } from '@/components/ui/DataTable.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import PasswordLinkDialog from '@/components/domain/PasswordLinkDialog.vue'
import OperatorDrawer from '@/components/domain/OperatorDrawer.vue'
import { areaState, assignable, escalation, groupCatalog, roleDiff, toggleArea, toggleCap, CONTENT_ACCESS, ADMIN_ONLY, type Cap } from '@/utils/operatorRoles'
import type { components } from '@/api/schema'

type Role = components['schemas']['OperatorRole']
type Operator = components['schemas']['Operator']

const { t } = useI18n()
const { can, me } = useAuth()
const { push } = useToasts()
const canManage = computed(() => can('operator.team.manage'))

const operators = useLoad(() => unwrap(api.GET('/system/operators', { params: { query: query({ perPage: 100, sort: 'name' }) } })))
const roles = useLoad(() => unwrap(api.GET('/system/operator-roles')))
const catalog = useLoad(() => unwrap(api.GET('/system/operator-capabilities')))
const items = computed<Cap[]>(() => (catalog.data.value?.items ?? []) as Cap[])
const loading = computed(() => operators.loading.value || roles.loading.value || catalog.loading.value)
const error = computed(() => operators.error.value || roles.error.value || catalog.error.value)

const roleName = (r: { id: string; name: string; builtin: boolean }) => (r.builtin ? t(`team.role.${r.id}.name`) : r.name)
const roleOptions = (current: string) => (roles.data.value?.items ?? [])
  .filter((r) => r.id === current || (!r.legacy && assignable(r, items.value))) // a legacy role is not given out again
  .map((r) => ({ value: r.id, label: roleName(r) }))

const opColumns = computed<Column[]>(() => [
  { key: 'name', label: t('team.col.name') }, { key: 'email', label: t('team.col.email'), hideSmall: true },
  { key: 'role', label: t('team.col.role') }, { key: 'status', label: t('team.col.status'), hideSmall: true },
  ...(canManage.value ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])

const rows = computed(() => operators.data.value?.items ?? [])
const selection = useSelection<Operator>((o) => o.id, rows, computed(() => rows.value.length))
const guardOf = (o: Operator) => operatorGuard(o, me.value?.id, rows.value)
const opened = ref<Operator | null>(null)
const removingOperator = ref<Operator | null>(null)
const linking = ref<Operator | null>(null)
const requestLink = (op: Operator) => (options: { sendEmail: boolean; returnLink: boolean; expiresInHours: number }) =>
  unwrap(api.POST('/system/operators/{userId}/password-link', { params: { path: { userId: op.id } }, body: options }))

// Bulk: deactivate or remove the ticked operators one after the other; oneself and the last active administrator are skipped, a server refusal stops with its message
const bulkBusy = ref(false)
const bulkRemoving = ref(false)
const picked = computed(() => rows.value.filter((o) => selection.isSelected(o)))
async function bulk(action: 'disabled' | 'remove') {
  const plan = planOperatorBulk(picked.value, rows.value, me.value?.id, action)
  bulkBusy.value = true
  failure.value = ''
  let done = 0
  try {
    for (const op of plan.run) {
      if (action === 'remove') await unwrap(api.DELETE('/system/operators/{userId}', { params: { path: { userId: op.id } } }))
      else await unwrap(api.PATCH('/system/operators/{userId}', { params: { path: { userId: op.id } }, body: { status: 'disabled' } }))
      done++
    }
    push(`${t('members.bulk_done', { count: done })}${plan.skipped.length ? ` ${t('team.bulk_skipped', { count: plan.skipped.length })}` : ''}`)
    selection.clear()
  } catch (e) { failure.value = `${t('members.bulk_done', { count: done })} ${errorMessage(e)}` } finally { bulkBusy.value = false; await Promise.all([operators.reload(), roles.reload()]) }
}
const reloadAll = () => Promise.all([operators.reload(), roles.reload()])
const removeOperator = (op: Operator) => async () => {
  await unwrap(api.DELETE('/system/operators/{userId}', { params: { path: { userId: op.id } } }))
  push(t('team.removed', { name: op.name }))
  await Promise.all([operators.reload(), roles.reload()])
}

const failure = ref('')
const assigning = ref('')
async function assign(op: Operator, roleId: string) {
  if (roleId === op.role.id) return
  assigning.value = op.id
  failure.value = ''
  try {
    const updated = await unwrap(api.PUT('/system/operators/{userId}/role', { params: { path: { userId: op.id } }, body: { roleId } }))
    push(t('team.assign.done', { name: op.name, role: roleName(updated.role) }))
    await Promise.all([operators.reload(), roles.reload()])
  } catch (e) {
    failure.value = errorMessage(e)
    await operators.reload()
  } finally { assigning.value = '' }
}

// Role editor (HP-10): roles are fixed; the permissions of support, technician and readonly can be adjusted, nothing is created or deleted
const editing = ref<Role | null>(null)
const readOnly = computed(() => editing.value?.adjustable !== true || !canManage.value)
const draft = reactive({ search: '' })
const selected = ref<Set<string>>(new Set())
const busy = ref(false)
const editorError = ref('')
const groups = computed(() => groupCatalog(items.value, t, draft.search))
const over = computed(() => escalation(selected.value, items.value))
const lockedCap = (id: string) => ADMIN_ONLY.includes(id) // only the administrator holds these

function open(role: Role) {
  editing.value = role
  editorError.value = ''
  draft.search = ''
  selected.value = new Set(role.capabilities)
}
const roleLabel = computed(() => (editing.value ? roleName(editing.value) : ''))
const editorTitle = computed(() => (readOnly.value ? t('team.editor.title_view', { name: roleLabel.value }) : t('team.editor.title_edit', { name: roleLabel.value })))
const diff = computed(() => (editing.value ? roleDiff(editing.value.capabilities, selected.value) : null))
const isDefault = computed(() => !!editing.value && roleDiff(editing.value.defaultCapabilities, selected.value).added.length + roleDiff(editing.value.defaultCapabilities, selected.value).removed.length === 0)
const resetToDefaults = () => { if (editing.value) selected.value = new Set(editing.value.defaultCapabilities) }

async function save() {
  if (editing.value === null || readOnly.value) return
  busy.value = true
  editorError.value = ''
  try {
    await unwrap(api.PATCH('/system/operator-roles/{roleId}', { params: { path: { roleId: editing.value.id } }, body: { capabilities: [...selected.value].sort() } }))
    push(t('team.saved', { name: roleLabel.value }))
    editing.value = null
    await Promise.all([roles.reload(), operators.reload()])
  } catch (e) { editorError.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <div class="page">
    <PageHeader :title="t('team.title')" :subtitle="t('team.subtitle')" />
    <p v-if="!canManage" class="note"><Lock :size="14" aria-hidden="true" /> {{ t('team.admin_only') }}</p>

    <LoadState :loading="loading" :error="error" :ready="!!operators.data.value && !!roles.data.value">
      <p v-if="failure" class="err" role="alert">{{ failure }}</p>

      <Card :title="t('team.operators.title')">
        <div v-if="canManage && selection.count.value > 0" class="bulk" role="region" :aria-label="t('members.bulk')">
          <strong>{{ t('members.bulk_selected', { count: selection.count.value }) }}</strong>
          <Button size="s" :icon="UserX" :busy="bulkBusy" @click="bulk('disabled')">{{ t('members.deactivate') }}</Button>
          <Button size="s" variant="danger" :icon="Trash2" :busy="bulkBusy" @click="bulkRemoving = true">{{ t('common.remove') }}</Button>
          <Button size="s" variant="ghost" @click="selection.clear()">{{ t('common.cancel') }}</Button>
        </div>
        <DataTable
          :rows="rows" :columns="opColumns" :row-key="(o: Operator) => o.id" :caption="t('team.operators.caption')"
          :selection="canManage ? selection : undefined" :row-click="(o: Operator) => (opened = o)"
        >
          <template #cell-name="{ row }">
            {{ row.name }} <Badge v-if="row.id === me?.id" tone="info">{{ t('team.you') }}</Badge>
          </template>
          <template #cell-email="{ row }">{{ row.email }}</template>
          <template #cell-role="{ row }">
            <SelectField
              :label="t('team.assign.label', { name: row.name })" :model-value="row.role.id" :options="roleOptions(row.role.id)"
              :disabled="!canManage || assigning === row.id" :hint="t('team.assign.hint')" :help="t('team.assign.help')" :example="t('team.assign.example')"
              @update:model-value="(v: string) => assign(row, v)"
            />
          </template>
          <template #cell-status="{ row }"><Badge :tone="row.status === 'active' ? 'ok' : 'neutral'" dot>{{ t(`team.status.${row.status}`) }}</Badge></template>
          <template #cell-actions="{ row }"><Button size="s" variant="ghost" :icon="KeyRound" @click="linking = row">{{ t('pwlink.action') }}</Button></template>
        </DataTable>
        <p v-if="(operators.data.value?.items ?? []).length === 0" class="muted">{{ t('team.operators.empty') }}</p>
      </Card>

      <Card :title="t('team.roles.title')">
        <ul class="roles">
          <li v-for="r in roles.data.value?.items ?? []" :key="r.id" class="role">
            <div class="head">
              <strong>{{ roleName(r) }}</strong>
              <Badge :tone="r.legacy ? 'warn' : 'neutral'">{{ r.legacy ? t('team.role.legacy') : t('team.role.builtin') }}</Badge>
              <Badge v-if="r.grantsContentAccess" tone="warn" :icon="ShieldCheck">{{ t('team.role.content_access') }}</Badge>
            </div>
            <p class="desc">{{ r.builtin ? t(`team.role.${r.id}.desc`) : (r.description ?? '') }}</p>
            <p class="meta">{{ t('team.role.operators', { count: r.operatorCount }) }} · {{ t('team.role.capcount', { count: r.capabilities.length }) }}</p>
            <div class="acts">
              <Button size="s" :icon="r.adjustable && canManage ? Pencil : Eye" safe @click="open(r)">{{ r.adjustable && canManage ? t('team.role.edit') : t('team.role.view') }}</Button>
            </div>
          </li>
        </ul>
      </Card>
    </LoadState>

    <FormDialog
      v-if="editing" :title="editorTitle" size="l" :busy="busy" :error="editorError" :hide-submit="readOnly" :disabled="over.length > 0"
      @close="editing = null" @submit="save"
    >
      <p class="muted">{{ t(editing.legacy ? 'team.editor.legacy_note' : editing.adjustable ? 'team.editor.fixed_note' : 'team.editor.admin_note') }}</p>
      <Button v-if="!readOnly" variant="ghost" size="s" :icon="RotateCcw" :disabled="isDefault" @click="resetToDefaults">{{ t('team.editor.reset') }}</Button>

      <fieldset class="caps">
        <legend>{{ t('team.editor.caps.title') }} <span class="count">{{ t('team.editor.selected', { count: selected.size, total: items.length }) }}</span></legend>
        <TextField v-model="draft.search" :label="t('team.editor.search.label')" :hint="t('team.editor.search.hint')" :help="t('team.editor.search.help')" :example="t('team.editor.search.example')" />
        <p v-if="!readOnly" class="note">{{ t('team.editor.escalation') }}</p>
        <p v-if="groups.length === 0" class="muted">{{ t('team.editor.none_found') }}</p>
        <div v-for="g in groups" :key="g.area" class="area">
          <label class="area-head">
            <input
              type="checkbox" :checked="areaState(selected, g) === 'all'" :indeterminate.prop="areaState(selected, g) === 'some'" :disabled="readOnly"
              :aria-label="t('team.editor.area_all', { area: g.label })" @change="selected = toggleArea(selected, g, ($event.target as HTMLInputElement).checked)"
            />
            <strong>{{ g.label }}</strong>
          </label>
          <ul>
            <li v-for="c in g.caps" :key="c.id" :class="{ sensitive: c.id === CONTENT_ACCESS }">
              <label>
                <input type="checkbox" :checked="selected.has(c.id)" :disabled="readOnly || !c.held || lockedCap(c.id)" @change="selected = toggleCap(selected, c, ($event.target as HTMLInputElement).checked)" />
                <span>{{ c.label }}</span>
                <Badge v-if="c.sensitive" tone="warn" :icon="ShieldCheck">{{ t('team.editor.sensitive') }}</Badge>
                <span v-if="lockedCap(c.id) && !readOnly" class="muted small">{{ t('team.editor.admin_only_cap') }}</span>
                <span v-else-if="!c.held && !readOnly" class="muted small">{{ t('team.editor.not_held') }}</span>
              </label>
              <p v-if="c.id === CONTENT_ACCESS" class="explain">{{ t('team.cap.content.access.explain') }}</p>
            </li>
          </ul>
        </div>
        <p v-if="diff && !readOnly && (diff.added.length || diff.removed.length)" class="muted small">+{{ diff.added.length }} / −{{ diff.removed.length }}</p>
      </fieldset>
    </FormDialog>

    <PasswordLinkDialog v-if="linking" :name="linking.name" :request="requestLink(linking)" @close="linking = null" />
    <OperatorDrawer
      v-if="opened" :row="opened" :can-manage="canManage" :role-options="roleOptions(opened.role.id)" :guard="guardOf(opened)"
      @close="opened = null" @changed="reloadAll" @link="(o) => { opened = null; linking = o }" @remove="(o) => { opened = null; removingOperator = o }"
    />
    <ConfirmDialog v-if="removingOperator" :title="t('team.remove.title', { name: removingOperator.name })" :text="t('team.remove.text')" :confirm-label="t('common.remove')" danger :action="removeOperator(removingOperator)" @close="removingOperator = null" />
    <ConfirmDialog v-if="bulkRemoving" :title="t('team.bulk_remove_title', { count: selection.count.value })" :text="t('team.bulk_remove_text')" :confirm-label="t('common.remove')" danger :action="() => bulk('remove')" @close="bulkRemoving = false" />

  </div>
</template>

<style scoped>
.page { display: grid; gap: var(--sp-4); }
.note { display: flex; align-items: center; gap: var(--sp-2); color: var(--text-muted); margin: 0; }
.err { color: var(--danger-text, var(--danger)); margin: 0; }
.muted { color: var(--text-muted); }
.small { font-size: 0.85em; }
.bulk { display: flex; flex-wrap: wrap; align-items: center; gap: var(--sp-2); padding: var(--sp-2) var(--sp-3); margin-bottom: var(--sp-2); background: var(--accent-soft); border-radius: var(--radius); }
.roles { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr)); }
.role { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); align-content: start; }
.role .head { display: flex; flex-wrap: wrap; align-items: center; gap: var(--sp-2); }
.role .desc, .role .meta { margin: 0; }
.role .meta { color: var(--text-muted); font-size: 0.9em; }
.role .acts { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.caps { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-3); min-width: 0; }
.caps legend { font-weight: 600; padding: 0 var(--sp-2); }
.count { font-weight: 400; color: var(--text-muted); margin-left: var(--sp-2); }
.area { display: grid; gap: var(--sp-1); }
.area-head, .area li label { display: flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); cursor: pointer; }
.area ul { list-style: none; margin: 0; padding: 0 0 0 var(--sp-5); display: grid; }
.sensitive { background: var(--surface-2); border-radius: var(--radius); padding: 0 var(--sp-2); }
.explain { margin: 0 0 var(--sp-2) var(--sp-5); color: var(--text-muted); font-size: 0.9em; }
</style>
