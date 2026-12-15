<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Container, Plus } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePolling } from '@/composables/usePolling'
import { useTable } from '@/composables/useTable'
import ListView from '@/components/domain/ListView.vue'
import PageHeader from '@/components/domain/PageHeader.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import StackCreateDialog from './StackCreateDialog.vue'
import { STACK_STATUSES, shortCommit } from './stacks'
import type { ComposeStack } from '@/api/types'

/** All Compose stacks (operators): name, repository, ref, environment, status, current commit. */
const { t } = useI18n()
const { can } = useAuth()

const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<ComposeStack>((p) => unwrap(api.GET('/stacks', { params: { query: query(p) } })), { sort: 'name', filters })
usePolling(() => table.reload(), 15_000)
const creating = ref(false)

const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  { key: 'repo', label: t('stacks.col.repo'), hideSmall: true },
  { key: 'ref', label: t('stacks.col.ref'), hideSmall: true },
  { key: 'environmentId', label: t('stacks.col.environment'), hideSmall: true },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'commit', label: t('stacks.col.commit') },
  { key: 'services', label: t('stacks.col.services'), hideSmall: true },
])
const serviceCount = (s: ComposeStack) => Object.keys(s.config?.services ?? {}).length
</script>

<template>
  <PageHeader :title="t('stacks.title')" :subtitle="t('stacks.subtitle')">
    <Button v-if="can('stack.manage')" variant="primary" :icon="Plus" data-test="stack-create" @click="creating = true">{{ t('stacks.create.button') }}</Button>
  </PageHeader>
  <ListView
    :table="table" :columns="columns" :row-key="(s) => s.id" :row-to="(s) => `/stacks/${s.id}`" :caption="t('stacks.title')" :empty-title="t('stacks.empty')" :empty-text="t('stacks.empty_hint')" :empty-icon="Container"
    :filtered="!!filters.status"
  >
    <template #filters>
      <SelectField v-model="filters.status" :label="t('common.status')" :empty="t('common.all')" :options="STACK_STATUSES.map((s) => ({ value: s, label: t(`status.stack.${s}`) }))" />
    </template>
    <template v-if="can('stack.manage')" #empty-action><Button variant="primary" :icon="Plus" @click="creating = true">{{ t('stacks.create.button') }}</Button></template>
    <template #cell-name="{ row }"><RouterLink :to="`/stacks/${row.id}`"><strong>{{ row.name }}</strong></RouterLink></template>
    <template #cell-repo="{ row }"><code class="small">{{ row.repo }}</code></template>
    <template #cell-ref="{ row }"><code class="small">{{ row.ref }}</code></template>
    <template #cell-environmentId="{ row }"><RouterLink :to="`/environments/${row.environmentId}`" class="small">{{ t('stacks.col.environment_link') }}</RouterLink></template>
    <template #cell-status="{ row }"><StatusBadge kind="stack" :value="row.status" /></template>
    <template #cell-commit="{ row }"><code v-if="row.currentRevision?.commit">{{ shortCommit(row.currentRevision.commit) }}</code><span v-else class="muted">–</span></template>
    <template #cell-services="{ row }">{{ serviceCount(row) || '–' }}</template>
  </ListView>
  <StackCreateDialog v-if="creating" @close="creating = false" />
</template>
