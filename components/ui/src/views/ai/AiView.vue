<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Package } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import { allSubscriptions } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Tabs from '@/components/ui/Tabs.vue'
import SelectField from '@/components/ui/SelectField.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import AiProvidersPanel from './AiProvidersPanel.vue'
import AiModelsPanel from './AiModelsPanel.vue'
import AiAssignmentsPanel from './AiAssignmentsPanel.vue'
import AiUsagePanel from './AiUsagePanel.vue'
import SubscriptionAiPanel from './SubscriptionAiPanel.vue'

const { t } = useI18n()
const { can, simple } = useAuth()
const operator = computed(() => can('ai.manage'))

const allowed = computed(() => (operator.value ? ['providers', 'models', 'assignments', 'usage'] : ['mine']))
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((x) => ({ id: x, label: t(`ai.tab.${x}`) })))

// Operator: assignments per customer
const customers = useLoad(async () => (operator.value ? (await unwrap(api.GET('/customers', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items : []))
const customerId = ref('')
watch(customers.data, (list) => { if (list?.length && !customerId.value) customerId.value = list[0].id })

// Customer: pick a subscription
const subs = useLoad(() => (operator.value ? Promise.resolve([]) : allSubscriptions()))
const subId = ref('')
watch(subs.data, (list) => { if (list?.length && !subId.value) subId.value = list[0].id })
</script>

<template>
  <PageHeader :title="t('ai.title')" :subtitle="operator ? t('ai.subtitle.operator') : simple ? t('ai.subtitle.simple') : t('ai.subtitle')" />
  <Tabs v-if="operator" v-model="tab" :items="tabs" :label="t('ai.title')" />

  <template v-if="operator">
    <AiProvidersPanel v-if="tab === 'providers'" />
    <AiModelsPanel v-else-if="tab === 'models'" />
    <div v-else-if="tab === 'assignments'" class="stack">
      <LoadState :loading="customers.loading.value" :error="customers.error.value" :ready="!!customers.data.value" @retry="customers.reload()">
        <EmptyState v-if="!customers.data.value?.length" :icon="Package" :title="t('ai.assign.no_customers')" />
        <template v-else>
          <SelectField v-model="customerId" class="pick" :label="t('subscriptions.customer')" :options="customers.data.value.map((c) => ({ value: c.id, label: c.name }))" />
          <AiAssignmentsPanel v-if="customerId" :key="customerId" :customer-id="customerId" />
        </template>
      </LoadState>
    </div>
    <AiUsagePanel v-else />
  </template>

  <LoadState v-else :loading="subs.loading.value" :error="subs.error.value" :ready="!!subs.data.value" @retry="subs.reload()">
    <EmptyState v-if="!subs.data.value?.length" :icon="Package" :title="t('overview.no_subscriptions')" :text="t('overview.no_subscriptions_hint')" />
    <div v-else class="stack">
      <SelectField v-if="subs.data.value.length > 1" v-model="subId" class="pick" :label="t('backups.subscription')" :options="subs.data.value.map((s) => ({ value: s.id, label: s.name }))" />
      <SubscriptionAiPanel v-if="subId" :key="subId" :subscription-id="subId" />
    </div>
  </LoadState>
</template>

<style scoped>
.pick { max-width: 26rem; }
</style>
