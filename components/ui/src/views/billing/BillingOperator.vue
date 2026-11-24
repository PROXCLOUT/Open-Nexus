<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { FlaskConical } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Badge from '@/components/ui/Badge.vue'
import OverviewTab from './OverviewTab.vue'
import CustomersTab from './CustomersTab.vue'
import SettingsTab from './SettingsTab.vue'
import PricesTab from './PricesTab.vue'
import ReconcileTab from './ReconcileTab.vue'
import EventsTab from './EventsTab.vue'

/** Operator billing: overview, connector settings, price mapping, reconciliation, webhook log. Test mode is flagged permanently. */
const { t } = useI18n()
const ids = ['overview', 'customers', 'settings', 'prices', 'reconcile', 'events']
const tab = useTabQuery(computed(() => ids))
const items = computed(() => ids.map((id) => ({ id, label: t(`billing.tab.${id}`) })))
const { data } = useLoad(() => unwrap(api.GET('/system/billing')))
</script>

<template>
  <PageHeader :title="t('billing.title')" :subtitle="t('billing.subtitle')">
    <template #status><Badge v-if="data?.enabled && data.mode === 'test'" tone="warn" :icon="FlaskConical">{{ t('billing.test_mode') }}</Badge></template>
  </PageHeader>
  <Tabs v-model="tab" :items="items" :label="t('billing.title')" />
  <OverviewTab v-if="tab === 'overview'" />
  <CustomersTab v-else-if="tab === 'customers'" />
  <SettingsTab v-else-if="tab === 'settings'" />
  <PricesTab v-else-if="tab === 'prices'" />
  <ReconcileTab v-else-if="tab === 'reconcile'" />
  <EventsTab v-else />
</template>
