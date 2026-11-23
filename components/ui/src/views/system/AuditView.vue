<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import AuditEvents from '@/components/domain/AuditEvents.vue'
import AuditChain from '@/components/domain/AuditChain.vue'
import AuditExport from '@/components/domain/AuditExport.vue'
import BulkHistory from '@/views/bulk/BulkHistory.vue'
import Tabs from '@/components/ui/Tabs.vue'

/** Protokoll: events, hash chain with checkpoints, offsite copy, and the history of bulk operations (owned by the bulk area). */
const { t } = useI18n()
const TABS = [
  { id: 'events', component: AuditEvents },
  { id: 'chain', component: AuditChain },
  { id: 'export', component: AuditExport },
  { id: 'bulk', component: BulkHistory },
]
const allowed = computed(() => TABS.map((x) => x.id))
const tab = useTabQuery(allowed)
const tabs = computed(() => TABS.map((x) => ({ id: x.id, label: t(`audit.tab.${x.id}`) })))
const active = computed(() => TABS.find((x) => x.id === tab.value))
</script>

<template>
  <PageHeader :title="t('audit.title')" :subtitle="t('audit.subtitle')" />
  <Tabs v-model="tab" :items="tabs" :label="t('audit.title')" />
  <component :is="active?.component" v-if="active" :key="active.id" />
</template>
