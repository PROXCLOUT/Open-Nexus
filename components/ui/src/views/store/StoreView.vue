<script setup lang="ts">
import { ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Gift, Tag, Store, ShieldCheck, BadgeCheck, Users, Wrench, PackagePlus } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Badge from '@/components/ui/Badge.vue'
import { priceBadge } from '@/utils/storePrice'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Store: app templates (one-click services) and extensions, with trust level and class so that the origin is always visible. */
const { t, te } = useI18n()
const route = useRoute()
const { simple, can } = useAuth()
const initialKind = typeof route.query.kind === 'string' ? route.query.kind : ''
const filters = ref<Record<string, string>>({ kind: initialKind, category: '' })
const categories = ['cms', 'files', 'automation', 'monitoring', 'analytics', 'security', 'development', 'integration', 'other']

const table = useTable<S['StoreItem']>((p) => unwrap(api.GET('/store', { params: { query: query(p) } })), { sort: 'name', filters })
const trustIcon = { official: BadgeCheck, verified: ShieldCheck, community: Users, local: Wrench } as const
const trustTone = { official: 'ok', verified: 'info', community: 'warn', local: 'neutral' } as const
const description = (i: S['StoreItem']) => (i.description ? i.description.slice(0, 160) : te(i.descriptionKey) ? t(i.descriptionKey) : '')
</script>

<template>
  <PageHeader :title="t('store.title')" :subtitle="simple ? t('store.subtitle.simple') : t('store.subtitle')">
    <Button v-if="can('store.manage')" :icon="PackagePlus" to="/system/store-items">{{ t('storeadmin.manage') }}</Button>
  </PageHeader>
  <StepIntro :what="simple ? t('store.intro.simple') : t('store.intro')" :next="t('store.intro_next')" class="intro" />
  <div class="filters">
    <SelectField v-model="filters.kind" class="flt" :label="t('store.kind_label')" :empty="t('common.all')" :options="['template', 'extension'].map((k) => ({ value: k, label: t(`store.kind.${k}`) }))" />
    <SelectField v-model="filters.category" class="flt" :label="t('store.category_label')" :empty="t('common.all')" :options="categories.map((k) => ({ value: k, label: t(`store.category.${k}`) }))" />
  </div>
  <p v-if="table.error.value" class="err" role="alert">{{ table.error.value }}</p>
  <ul v-else-if="table.items.value.length" class="plain grid wide cards">
    <li v-for="row in table.items.value" :key="row.id">
      <RouterLink :to="`/store/${row.id}`" class="tile">
        <span class="top"><strong>{{ row.name }}</strong><Badge :tone="trustTone[row.trust]" :icon="trustIcon[row.trust]">{{ t(`store.trust.${row.trust}`) }}</Badge></span>
        <span class="price">
          <Badge :tone="priceBadge(row.pricing).tone" :icon="priceBadge(row.pricing).tone === 'ok' ? Gift : Tag">{{ t(priceBadge(row.pricing).key, priceBadge(row.pricing).params) }}</Badge>
          <s v-if="priceBadge(row.pricing).struck" class="small muted">{{ priceBadge(row.pricing).struck }}</s>
        </span>
        <span v-if="description(row)" class="small muted">{{ description(row) }}</span>
        <span class="small faint meta"><span>{{ t(`store.kind.${row.kind}`) }} · {{ t(`store.category.${row.category}`) }}</span><span class="mono">{{ row.version }}</span></span>
      </RouterLink>
    </li>
  </ul>
  <EmptyState v-else-if="!table.loading.value && filters.kind === 'extension' && !filters.category" :icon="Store" :title="t('store.empty_extensions')" :text="can('store.manage') ? t('store.empty_extensions_hint_op') : t('store.empty_extensions_hint')" />
  <EmptyState v-else-if="!table.loading.value" :icon="Store" :title="t('store.empty')" :text="t('store.empty_hint')" />
</template>

<style scoped>
.intro { margin-bottom: var(--sp-4); }
.filters { display: flex; gap: var(--sp-3); flex-wrap: wrap; margin-bottom: var(--sp-4); }
.tile { display: grid; gap: var(--sp-2); align-content: start; height: 100%; padding: var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); box-shadow: var(--hl), var(--shadow-1); color: var(--text); text-decoration: none; transition: border-color var(--ease), box-shadow var(--ease), transform var(--ease); }
.tile:hover { border-color: var(--accent); box-shadow: var(--hl), var(--glow); }
.price { display: flex; align-items: center; gap: var(--sp-2); }
.top { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-2); }
.meta { display: flex; justify-content: space-between; gap: var(--sp-2); }
</style>
