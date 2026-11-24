<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Server, Plus, Pencil, Trash2, Stethoscope, Copy, Info } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import DataTable from '@/components/ui/DataTable.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import ServerFormDialog from './ServerFormDialog.vue'
import ServerDetailDialog from './ServerDetailDialog.vue'
import ReplicationDialog from './ReplicationDialog.vue'
import type { S } from '@/api/types'

type Srv = S['MailServer']
const props = defineProps<{ servers: Srv[]; loading: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t, n } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const creating = ref(false)
const editing = ref<Srv | null>(null)
const detail = ref<Srv | null>(null)
const replicating = ref<Srv | null>(null)

const columns = computed(() => [
  { key: 'name', label: t('mailadmin.col.name') },
  { key: 'hostname', label: t('mailadmin.col.hostname'), hideSmall: true },
  { key: 'type', label: t('mailadmin.col.type'), hideSmall: true },
  { key: 'status', label: t('common.status') },
  { key: 'ptr', label: t('mailadmin.col.ptr'), hideSmall: true },
  { key: 'domainCount', label: t('mailadmin.col.domains') },
  { key: 'replication', label: t('mailadmin.col.replication'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])
const ptrTone = (s?: string) => (s === 'ok' ? 'ok' : s === 'unknown' || !s ? 'neutral' : 'warn')
const replTone = (s: string) => (s === 'in_sync' ? 'ok' : s === 'failed' ? 'danger' : s === 'off' ? 'neutral' : 'warn')
const peerName = (id?: string | null) => props.servers.find((s) => s.id === id)?.name ?? id ?? ''

function remove(s: Srv) {
  confirmPlan({
    title: t('mailadmin.server.delete_title', { name: s.name }),
    request: (confirm) => api.DELETE('/mail/servers/{mailServerId}', { params: { path: { mailServerId: s.id } }, body: { confirm } }),
    onDone: () => { push(t('mailadmin.server.deleted')); emit('changed') },
  })
}
function saved() { creating.value = false; editing.value = null; push(t('mailadmin.server.saved')); emit('changed') }
</script>

<template>
  <div class="stack">
    <div class="row end"><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('mailadmin.server.create') }}</Button></div>
    <div class="panel">
      <EmptyState v-if="!loading && !servers.length" :icon="Server" :title="t('mailadmin.empty.no_servers')" :text="t('mailadmin.empty.no_servers_hint')">
        <Button variant="primary" :icon="Plus" @click="creating = true">{{ t('mailadmin.server.create') }}</Button>
      </EmptyState>
      <DataTable v-else :rows="servers" :columns="columns" :row-key="(s: Srv) => s.id" :loading="loading" :caption="t('mailadmin.tab.servers')">
        <template #cell-name="{ row }"><span class="row"><strong>{{ row.name }}</strong><Badge v-if="row.isDefault" tone="info">{{ t('mailadmin.server.default') }}</Badge></span></template>
        <template #cell-hostname="{ row }"><code>{{ row.hostname }}</code></template>
        <template #cell-type="{ row }">{{ t(`mailadmin.type.${row.type}`) }}</template>
        <template #cell-status="{ row }"><StatusBadge kind="mailserver" :value="row.status" /></template>
        <template #cell-ptr="{ row }"><Badge :tone="ptrTone(row.ptr?.status)">{{ row.ptr ? t(`mailadmin.ptr.${row.ptr.status}`) : '–' }}</Badge></template>
        <template #cell-domainCount="{ row }">{{ n(row.domainCount) }}</template>
        <template #cell-replication="{ row }">
          <div class="stack-s">
            <Badge :tone="replTone(row.replication.status)">{{ t(`mailadmin.repl.status.${row.replication.status}`) }}</Badge>
            <span v-if="row.replication.role !== 'none'" class="small muted">{{ t(`mailadmin.repl.role.${row.replication.role}`) }} · {{ peerName(row.replication.peerServerId) }}<template v-if="row.replication.lagSeconds != null"> · {{ t('mailadmin.repl.lag', { seconds: row.replication.lagSeconds }) }}</template></span>
          </div>
        </template>
        <template #cell-actions="{ row }">
          <div class="row end">
            <Button size="s" variant="ghost" :icon="Info" @click="detail = row">{{ t('mailadmin.server.details') }}</Button>
            <Button size="s" variant="ghost" :icon="Stethoscope" @click="detail = row">{{ t('mailadmin.check.run') }}</Button>
            <Button size="s" variant="ghost" :icon="Pencil" @click="editing = row">{{ t('common.edit') }}</Button>
            <Button size="s" variant="ghost" :icon="Copy" @click="replicating = row">{{ t('mailadmin.repl.action') }}</Button>
            <Button size="s" variant="ghost" :icon="Trash2" @click="remove(row)">{{ t('common.remove') }}</Button>
          </div>
        </template>
      </DataTable>
    </div>
    <ServerFormDialog v-if="creating" @close="creating = false" @saved="saved" />
    <ServerFormDialog v-if="editing" :server="editing" @close="editing = null" @saved="saved" />
    <ServerDetailDialog v-if="detail" :server="detail" @close="detail = null" @changed="emit('changed')" />
    <ReplicationDialog v-if="replicating" :server="replicating" :servers="servers" @close="replicating = null" @changed="emit('changed')" />
  </div>
</template>
