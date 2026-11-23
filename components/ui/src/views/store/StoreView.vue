<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Store, ShieldCheck, BadgeCheck, Users } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Store: app templates (one-click services) and extensions, with trust level and class so that the origin is always visible. */
const { t, te } = useI18n()
const route = useRoute()
const { simple } = useAuth()
const initialKind = typeof route.query.kind === 'string' ? route.query.kind : ''
const filters = ref<Record<string, string>>({ kind: initialKind, category: '' })
const categories = ['cms', 'files', 'automation', 'monitoring', 'analytics', 'security', 'development', 'integration', 'other']

const table = useTable<S['StoreItem']>((p) => unwrap(api.GET('/store', { params: { query: query(p) } })), { sort: 'name', filters })
const columns = computed(() => [
  { key: 'name', label: t('common.name'), sortable: true },
  { key: 'kind', label: t('store.kind_label'), hideSmall: true },
  { key: 'category', label: t('store.category_label'), hideSmall: true },
  { key: 'trust', label: t('store.trust_label') },
  { key: 'version', label: t('store.version'), hideSmall: true },
])
const trustIcon = { official: BadgeCheck, verified: ShieldCheck, community: Users } as const
const trustTone = { official: 'ok', verified: 'info', community: 'warn' } as const
const description = (i: S['StoreItem']) => (te(i.descriptionKey) ? t(i.descriptionKey) : '')
</script>

<template>
  <PageHeader :title="t('store.title')" :subtitle="simple ? t('store.subtitle.simple') : t('store.subtitle')" />
  <StepIntro :what="simple ? t('store.intro.simple') : t('store.intro')" :next="t('store.intro_next')" class="intro" />
  <ListView
    :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('store.title')" :empty-icon="Store" :empty-title="t('store.empty')" :empty-text="t('store.empty_hint')"
    :filtered="!!filters.kind || !!filters.category"
  >
    <template #filters>
      <SelectField v-model="filters.kind" class="flt" :label="t('store.kind_label')" :empty="t('common.all')" :options="['template', 'extension'].map((k) => ({ value: k, label: t(`store.kind.${k}`) }))" />
      <SelectField v-model="filters.category" class="flt" :label="t('store.category_label')" :empty="t('common.all')" :options="categories.map((k) => ({ value: k, label: t(`store.category.${k}`) }))" />
    </template>
    <template #cell-name="{ row }">
      <div class="stack-s">
        <RouterLink :to="`/store/${row.id}`" class="entity-link">{{ row.name }}</RouterLink>
        <span v-if="description(row)" class="small muted">{{ description(row) }}</span>
      </div>
    </template>
    <template #cell-kind="{ row }">{{ t(`store.kind.${row.kind}`) }}</template>
    <template #cell-category="{ row }">{{ t(`store.category.${row.category}`) }}</template>
    <template #cell-trust="{ row }"><Badge :tone="trustTone[row.trust]" :icon="trustIcon[row.trust]">{{ t(`store.trust.${row.trust}`) }}</Badge></template>
  </ListView>
</template>

<style scoped>
.intro { margin-bottom: var(--sp-3); }
</style>
