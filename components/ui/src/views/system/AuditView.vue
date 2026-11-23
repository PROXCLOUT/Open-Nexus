<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ScrollText } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

const { t, te } = useI18n()
const filters = ref<Record<string, string>>({ action: '', actor: '', from: '', to: '' })
const table = useTable<S['AuditEntry']>((p) => unwrap(api.GET('/system/audit', { params: { query: query(p) } })), { sort: '-at', perPage: 50, filters })
const columns = computed(() => [
  { key: 'at', label: t('audit.time'), sortable: true },
  { key: 'actor', label: t('audit.actor'), sortable: true },
  { key: 'action', label: t('audit.action'), sortable: true },
  { key: 'target', label: t('audit.target'), hideSmall: true },
])
const actionText = (a: string) => (te(`audit.actions.${a}`) ? t(`audit.actions.${a}`) : a)
const active = computed(() => Object.values(filters.value).some(Boolean))
</script>

<template>
  <PageHeader :title="t('audit.title')" :subtitle="t('audit.subtitle')" />
  <ListView :table="table" :columns="columns" :row-key="(e) => e.id" :caption="t('audit.title')" :empty-title="t('audit.empty')" :empty-text="t('audit.empty_hint')" :empty-icon="ScrollText" :filtered="active">
    <template #filters>
      <TextField v-model="filters.actor" :label="t('audit.actor')" class="flt" />
      <TextField v-model="filters.action" :label="t('audit.action')" class="flt" mono />
      <TextField v-model="filters.from" type="date" :label="t('audit.from')" class="flt" />
      <TextField v-model="filters.to" type="date" :label="t('audit.to')" class="flt" />
    </template>
    <template #cell-at="{ row }"><time :datetime="row.at" class="nowrap">{{ formatDate(row.at) }}</time></template>
    <template #cell-action="{ row }"><div class="stack-s"><span>{{ actionText(row.action) }}</span><code class="small faint">{{ row.action }}</code></div></template>
    <template #cell-target="{ row }"><code class="small">{{ row.target }}</code></template>
  </ListView>
</template>

<style scoped>
.flt { width: 9.5rem; }
</style>
