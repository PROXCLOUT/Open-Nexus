<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Server, Table2 } from 'lucide-vue-next'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import MonitoringServer from './MonitoringServer.vue'
import MonitoringBreakdown from './MonitoringBreakdown.vue'

/** Operator monitoring: the whole server (graphs, capacity) and the utilisation by customer, subscription, project, environment and service. */
const { t } = useI18n()
const tab = useTabQuery(computed(() => ['server', 'breakdown']))
const tabs = computed(() => [
  { id: 'server', label: t('sysmon.tab.server'), icon: Server },
  { id: 'breakdown', label: t('sysmon.tab.breakdown'), icon: Table2 },
])
</script>

<template>
  <PageHeader :title="t('sysmon.title')" :subtitle="t('sysmon.subtitle')" />
  <Tabs v-model="tab" :items="tabs" :label="t('sysmon.title')" />
  <div class="body" role="tabpanel">
    <MonitoringServer v-if="tab === 'server'" />
    <MonitoringBreakdown v-else />
  </div>
</template>

<style scoped>
.body { margin-top: var(--sp-4); }
</style>
