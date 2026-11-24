<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import OverviewPanel from './panels/OverviewPanel.vue'
import FindingsPanel from './panels/FindingsPanel.vue'
import RulesPanel from './panels/RulesPanel.vue'
import ExceptionsPanel from './panels/ExceptionsPanel.vue'
import QuarantinesPanel from './panels/QuarantinesPanel.vue'
import EvidencePanel from './panels/EvidencePanel.vue'
import VulnerabilitiesPanel from './panels/VulnerabilitiesPanel.vue'

/** Operator security center: layers with evidence, findings, rules, exceptions, quarantine, evidence. Audit lives under "Protokoll". */
const { t } = useI18n()
const { can } = useAuth()
const TABS = [
  { id: 'overview', show: () => true, component: OverviewPanel },
  { id: 'findings', show: () => true, component: FindingsPanel },
  { id: 'vulnerabilities', show: () => can('vulnerability.read'), component: VulnerabilitiesPanel },
  { id: 'rules', show: () => true, component: RulesPanel },
  { id: 'exceptions', show: () => can('security.exceptions.manage'), component: ExceptionsPanel },
  { id: 'quarantines', show: () => true, component: QuarantinesPanel },
  { id: 'evidence', show: () => can('security.evidence.read'), component: EvidencePanel },
]
const allowed = computed(() => TABS.filter((x) => x.show()).map((x) => x.id))
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((id) => ({ id, label: t(`security.tab.${id}`) })))
const active = computed(() => TABS.find((x) => x.id === tab.value))
</script>

<template>
  <PageHeader :title="t('security.title')" :subtitle="t('security.subtitle')" />
  <StepIntro class="intro" :what="t('security.intro_what')" :next="t('security.intro_next')" />
  <Tabs v-model="tab" :items="tabs" :label="t('security.title')" />
  <component :is="active?.component" v-if="active" :key="active.id" />
</template>

<style scoped>
.intro { margin-bottom: var(--sp-4); }
</style>
