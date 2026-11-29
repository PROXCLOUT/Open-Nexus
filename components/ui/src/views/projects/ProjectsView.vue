<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { FolderKanban, Plus } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import ProjectBadge from '@/components/domain/ProjectBadge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import BulkBar from '@/components/domain/BulkBar.vue'
import { useSelection } from '@/composables/useSelection'
import { canBulkDelete } from '@/views/bulk/deleteKinds'
import ProjectCreateDialog from './ProjectCreateDialog.vue'
import type { S } from '@/api/types'

const { t } = useI18n()
/** Standalone page, or embedded as a section of a subscription / customer (`subscriptionId` / `customerId`). `?subscriptionId=` filters the standalone page. */
const props = defineProps<{ subscriptionId?: string; customerId?: string }>()
const router = useRouter()
const route = useRoute()
const embedded = computed(() => !!props.subscriptionId || !!props.customerId)
const subscriptionFilter = computed(() => props.subscriptionId ?? (typeof route.query.subscriptionId === 'string' ? route.query.subscriptionId : undefined))
const { can, simple, isOperator, singleOwner } = useAuth()
const filters = ref<Record<string, string>>({ status: '' })
const creating = ref(false)
const statuses = ['provisioning', 'active', 'suspended', 'quarantined', 'pending_deletion', 'error']

const table = useTable<S['Project']>((p) => unwrap(api.GET('/projects', { params: { query: query({ ...p, subscriptionId: subscriptionFilter.value, customerId: props.customerId }) } })), { sort: 'name', filters })
// Multi-selection: checkbox column + "Auswahl löschen" (one plan, one reason, one signature per server)
const selection = useSelection<S['Project']>((r) => r.id, table.items, table.total)
const bulkOn = computed(() => canBulkDelete('project', can))
const bulkFilter = computed(() => ({ ...filters.value, subscriptionId: subscriptionFilter.value, customerId: props.customerId }))
const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  ...(singleOwner.value ? [] : [{ key: 'subscriptionName', label: t('projects.subscription'), hideSmall: true }]),
  ...(isOperator.value && !singleOwner.value ? [{ key: 'customerName', label: t('projects.customer'), hideSmall: true }] : []),
  ...(!simple.value ? [{ key: 'nodeName', label: t('projects.server'), hideSmall: true }] : []),
  { key: 'environmentCount', label: t('projects.environments'), hideSmall: true, align: 'end' as const },
  { key: 'status', label: t('common.status'), sortable: true },
])
</script>

<template>
  <PageHeader v-if="!embedded" :title="t('projects.title')" :subtitle="simple ? t('projects.subtitle.simple') : t('projects.subtitle')" />
  <BulkBar v-if="bulkOn" delete-kind="project" :selection="selection" :total="table.total.value" :filter="bulkFilter" @done="table.reload()" />
  <ListView
    :selection="bulkOn ? selection : undefined" :table="table" :columns="columns" :row-key="(r) => r.id" :row-to="(r) => `/projects/${r.id}`" :caption="t('projects.title')" :empty-icon="FolderKanban" :filtered="!!filters.status"
    :empty-title="simple ? t('projects.empty.simple') : t('projects.empty')" :empty-text="simple ? t('projects.empty_hint.simple') : t('projects.empty_hint')"
  >
    <template #filters>
      <SelectField v-model="filters.status" class="flt" :label="t('common.status')" :empty="t('common.all')" :options="statuses.map((s) => ({ value: s, label: t(`project.status.${s}`) }))" />
    </template>
    <template v-if="can('project.create')" #actions><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('projects.create') }}</Button></template>
    <template v-if="can('project.create')" #empty-action><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('projects.create') }}</Button></template>
    <template #cell-name="{ row }"><RouterLink :to="`/projects/${row.id}`" class="entity-link">{{ row.name }}</RouterLink></template>
    <template #cell-subscriptionName="{ row }"><RouterLink :to="`/subscriptions/${row.subscriptionId}`">{{ row.subscriptionName ?? row.subscriptionId }}</RouterLink></template>
    <template #cell-nodeName="{ row }">{{ row.nodeName ?? row.nodeId }}</template>
    <template #cell-status="{ row }"><ProjectBadge family="project" :value="row.status" /></template>
  </ListView>
  <ProjectCreateDialog v-if="creating" @close="creating = false" @created="(id) => { creating = false; void router.push(`/projects/${id}`) }" />
</template>
