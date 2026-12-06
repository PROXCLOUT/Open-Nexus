<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Server, Plus, Pencil, Globe, ArrowRightFromLine, Trash2, Link2, KeyRound, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useDialogs } from '@/composables/useDialogs'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { usePolling } from '@/composables/usePolling'
import { formatDate, formatUptime } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Meter from '@/components/ui/Meter.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import JoinServerWizard from './JoinServerWizard.vue'
import type { NexusNode, S } from '@/api/types'

const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const allowed = ['nodes', 'cells', 'tokens']
const tab = useTabQuery(ref(allowed))
const tabs = computed(() => allowed.map((x) => ({ id: x, label: t(`servers.tab.${x}`) })))
const wizard = ref(false)

// Nodes
const nodes = useTable<NexusNode>((p) => unwrap(api.GET('/system/nodes', { params: { query: query(p) } })), { sort: 'name' })
usePolling(() => nodes.reload(), 30_000)
const nodeColumns = computed(() => [
  { key: 'name', label: t('servers.name'), sortable: true },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'roles', label: t('servers.roles'), hideSmall: true },
  { key: 'capacity', label: t('servers.capacity') },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const editing = ref<NexusNode | null>(null)
const form = reactive({ name: '', roles: [] as S['NodeRole'][] })
const busy = ref(false)
const error = ref('')
const allRoles: S['NodeRole'][] = ['web', 'mail', 'db', 'backup', 'build', 'ai']
function edit(n: NexusNode) { editing.value = n; error.value = ''; form.name = n.name; form.roles = [...n.roles] }
function toggleRole(r: S['NodeRole']) { const i = form.roles.indexOf(r); i >= 0 ? form.roles.splice(i, 1) : form.roles.push(r) }
async function saveNode() {
  if (!editing.value) return
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.PATCH('/system/nodes/{nodeId}', { params: { path: { nodeId: editing.value.id } }, body: { name: form.name, roles: form.roles } }))
    editing.value = null
    push(t('servers.saved'))
    void nodes.reload()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function drain(n: NexusNode) {
  confirmPlan({
    title: t('servers.drain_title', { name: n.name }),
    request: (confirm) => api.POST('/system/nodes/{nodeId}/drain', { params: { path: { nodeId: n.id } }, body: { confirm } }),
    onDone: () => { push(t('servers.drained')); void nodes.reload() },
  })
}
function remove(n: NexusNode) {
  confirmPlan({
    title: t('servers.remove_title', { name: n.name }),
    request: (confirm) => api.DELETE('/system/nodes/{nodeId}', { params: { path: { nodeId: n.id } }, body: { confirm } }),
    onDone: () => { push(t('servers.removed')); void nodes.reload() },
  })
}
const memPct = (n: NexusNode) => (n.memoryTotalMB ? `${Math.round(((n.memoryUsedMB ?? 0) / n.memoryTotalMB) * 100)} %` : '–')

// Cells
const cells = useTable<S['CellStatus']>((p) => unwrap(api.GET('/system/cells', { params: { query: query(p) } })), { sort: 'name' })
const cellColumns = computed(() => [
  { key: 'name', label: t('servers.cell'), sortable: true },
  { key: 'desired', label: t('servers.desired') },
  { key: 'actual', label: t('servers.actual') },
  { key: 'drift', label: t('servers.drift') },
])
const nodeName = (id?: string | null) => nodes.items.value.find((n) => n.id === id)?.name ?? id ?? '–'

// Join tokens
const tokens = useTable<S['JoinToken']>((p) => unwrap(api.GET('/system/nodes/join-tokens', { params: { query: query(p) } })), { sort: '-createdAt' })
const tokenColumns = computed(() => [
  { key: 'name', label: t('servers.name') },
  { key: 'roles', label: t('servers.roles'), hideSmall: true },
  { key: 'status', label: t('common.status') },
  { key: 'expiresAt', label: t('servers.expires'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const revoking = ref<S['JoinToken'] | null>(null)
const revoke = (tk: S['JoinToken']) => async () => {
  await unwrap(api.DELETE('/system/nodes/join-tokens/{joinTokenId}', { params: { path: { joinTokenId: tk.id } } }))
  push(t('servers.token_revoked'))
  void tokens.reload()
}
</script>

<template>
  <PageHeader :title="t('servers.title')" :subtitle="t('servers.subtitle')">
    <Button variant="primary" :icon="Plus" @click="wizard = true">{{ t('servers.connect') }}</Button>
  </PageHeader>
  <Tabs v-model="tab" :items="tabs" :label="t('servers.title')" />

  <ListView v-if="tab === 'nodes'" :table="nodes" :columns="nodeColumns" :row-key="(n) => n.id" :caption="t('servers.title')" :empty-title="t('servers.empty')" :empty-text="t('servers.empty_hint')" :empty-icon="Server" :searchable="false">
    <template #empty-action><Button variant="primary" :icon="Plus" @click="wizard = true">{{ t('servers.connect') }}</Button></template>
    <template #cell-name="{ row }">
      <div class="stack-s"><span class="row"><RouterLink :to="`/system/nodes/${row.id}`"><strong>{{ row.name }}</strong></RouterLink><Badge v-if="row.local" tone="info">{{ t('servers.local') }}</Badge></span>
        <span class="small muted">{{ row.version ? `${row.version} · ` : '' }}{{ t('servers.cells_count', { count: row.cells ?? 0 }) }} · {{ formatUptime(row.uptimeSeconds) }}</span></div>
    </template>
    <template #cell-status="{ row }"><div class="stack-s"><StatusBadge kind="node" :value="row.status" /><span v-if="row.healthy === false" class="small err">{{ t('servers.unhealthy') }}</span></div></template>
    <template #cell-roles="{ row }"><span class="row"><Badge v-for="r in row.roles" :key="r">{{ t(`servers.role.${r}`) }}</Badge></span></template>
    <template #cell-capacity="{ row }">
      <div v-if="row.memoryTotalMB" class="cap">
        <Meter :label="t('servers.memory')" :value="row.memoryUsedMB ?? 0" :max="row.memoryTotalMB" :text="`${memPct(row)} · ${row.cpuCount ?? '?'} ${t('servers.cpus')}`" />
      </div>
      <span v-else class="muted small">{{ row.lastSeenAt ? t('servers.last_seen', { date: formatDate(row.lastSeenAt, 'short') }) : '–' }}</span>
    </template>
    <template #cell-actions="{ row }">
      <div class="row end">
        <Button size="s" variant="ghost" :icon="Globe" :to="`/system/nodes/${row.id}`">{{ t('serverdomains.tab.domains') }}</Button>
        <Button size="s" variant="ghost" :icon="Pencil" @click="edit(row)">{{ t('common.edit') }}</Button>
        <template v-if="!row.local">
          <Button size="s" variant="ghost" :icon="ArrowRightFromLine" :disabled="row.status === 'draining'" @click="drain(row)">{{ t('servers.drain') }}</Button>
          <Button v-if="row.status === 'pending_approval'" size="s" variant="primary" :icon="ShieldCheck" :to="`/system/nodes/${row.id}`">{{ t('servers.admit.button') }}</Button>
          <Button size="s" variant="ghost" :icon="Trash2" @click="remove(row)">{{ t('common.remove') }}</Button>
        </template>
      </div>
    </template>
  </ListView>

  <ListView v-else-if="tab === 'cells'" :table="cells" :columns="cellColumns" :row-key="(c) => c.name" :caption="t('servers.tab.cells')" :empty-title="t('servers.no_cells')" :empty-icon="Link2" :searchable="false">
    <template #cell-name="{ row }"><div class="stack-s"><code>{{ row.name }}</code><span class="small muted">{{ nodeName(row.nodeId) }}</span></div></template>
    <template #cell-desired="{ row }">{{ t(`cell.desired.${row.desired}`) }}</template>
    <template #cell-actual="{ row }">{{ row.actual ? t(`cell.actual.${row.actual}`) : '–' }}</template>
    <template #cell-drift="{ row }"><Badge :tone="row.drift ? 'danger' : 'ok'" dot>{{ row.drift ? t('servers.drift_yes') : t('servers.drift_no') }}</Badge></template>
  </ListView>

  <ListView v-else :table="tokens" :columns="tokenColumns" :row-key="(x) => x.id" :caption="t('servers.tab.tokens')" :empty-title="t('servers.no_tokens')" :empty-text="t('servers.no_tokens_hint')" :empty-icon="KeyRound" :searchable="false">
    <template #cell-roles="{ row }"><span class="row"><Badge v-for="r in row.roles" :key="r">{{ t(`servers.role.${r}`) }}</Badge></span></template>
    <template #cell-status="{ row }"><StatusBadge kind="jointoken" :value="row.status" /></template>
    <template #cell-expiresAt="{ row }">{{ formatDate(row.expiresAt) }}</template>
    <template #cell-actions="{ row }"><Button v-if="row.status === 'pending'" size="s" variant="ghost" :icon="Trash2" @click="revoking = row">{{ t('servers.revoke') }}</Button></template>
  </ListView>

  <JoinServerWizard v-if="wizard" @close="wizard = false" @changed="tokens.reload()" />
  <FormDialog v-if="editing" :title="t('servers.edit', { name: editing.name })" :busy="busy" :error="error" size="s" @close="editing = null" @submit="saveNode">
    <TextField v-model="form.name" :label="t('servers.name')" required />
    <fieldset class="fs"><legend>{{ t('servers.roles') }}</legend>
      <label v-for="r in allRoles" :key="r" class="chk"><input type="checkbox" :checked="form.roles.includes(r)" @change="toggleRole(r)" /><span>{{ t(`servers.role.${r}`) }}</span></label>
    </fieldset>
  </FormDialog>
  <ConfirmDialog v-if="revoking" :title="t('servers.revoke')" :text="t('servers.revoke_text', { name: revoking.name })" :confirm-label="t('servers.revoke')" danger :action="revoke(revoking)" @close="revoking = null" />
</template>

<style scoped>
.cap { min-width: 11rem; max-width: 16rem; }
.fs { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); margin: 0; }
legend { font-weight: 600; padding: 0 var(--sp-1); }
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
</style>
