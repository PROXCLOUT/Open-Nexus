<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import { ArrowRight, KeyRound } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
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
  <p class="own" data-test="own-login">
    <KeyRound :size="16" aria-hidden="true" />
    <span><strong>{{ t('security.own_login') }}</strong> · {{ t('security.own_login_hint') }}</span>
    <Button to="/account/security" size="s" :icon="ArrowRight">{{ t('security.own_login_open') }}</Button>
  </p>
  <Tabs v-model="tab":items="tabs" :label="t('security.title')" />
  <component :is="active?.component" v-if="active" :key="active.id" />
</template>

<style scoped>
.intro { margin-bottom: var(--sp-3); }
.own { display: flex; align-items: center; gap: var(--sp-3); flex-wrap: wrap; margin: 0 0 var(--sp-4); padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); font-size: var(--fs-s); }
.own span { flex: 1; min-width: 14rem; }
</style>
