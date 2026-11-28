<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, ShieldCheck } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import Tabs from '@/components/ui/Tabs.vue'
import MfaPanel from './MfaPanel.vue'
import PasskeysPanel from './PasskeysPanel.vue'
import ApproverRegistration from './ApproverRegistration.vue'
import SessionsPanel from './SessionsPanel.vue'
import LoginHistoryPanel from './LoginHistoryPanel.vue'
import TeamReview from './TeamReview.vue'
import TokensPanel from './TokensPanel.vue'
import WarningsPanel from './WarningsPanel.vue'
import ReportSuspicion from './ReportSuspicion.vue'
import SupportAccessPanel from './SupportAccessPanel.vue'
import VulnerabilitiesPanel from '../panels/VulnerabilitiesPanel.vue'
import { defineComponent, h } from 'vue'

/** "Sicherheit" for customers (Festung 2.2): MFA, sessions and devices, sign-in history, team, tokens, warnings, report a suspicion, support access. Nothing more. */
const { t } = useI18n()
const { me, can } = useAuth()
const Stack = (...parts: unknown[]) => defineComponent({ setup: () => () => h('div', { class: 'stack' }, parts.map((p) => h(p as never))) })
const TABS = [
  { id: 'signin', show: () => true, component: Stack(MfaPanel, PasskeysPanel, ApproverRegistration) },
  { id: 'devices', show: () => true, component: Stack(SessionsPanel, LoginHistoryPanel) },
  { id: 'team', show: () => can('subscription.read'), component: TeamReview },
  { id: 'tokens', show: () => true, component: TokensPanel },
  { id: 'warnings', show: () => can('security.read'), component: WarningsPanel },
  { id: 'vulnerabilities', show: () => can('vulnerability.read'), component: VulnerabilitiesPanel },
  { id: 'support', show: () => can('support.access.manage'), component: SupportAccessPanel },
  { id: 'report', show: () => can('help.create'), component: ReportSuspicion },
]
const allowed = computed(() => TABS.filter((x) => x.show()).map((x) => x.id))
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((id) => ({ id, label: t(`accountsec.tab.${id}`) })))
const active = computed(() => TABS.find((x) => x.id === tab.value))
const protectedAccount = computed(() => !!me.value?.security?.mfaEnabled || (me.value?.security?.passkeys ?? 0) > 0)
</script>

<template>
  <PageHeader :title="t('security.title')" :subtitle="t('accountsec.subtitle.simple')" />
  <div class="banner" :class="protectedAccount ? 'good' : 'warn'" role="status">
    <component :is="protectedAccount ? ShieldCheck : ShieldAlert" :size="20" aria-hidden="true" />
    <span>{{ protectedAccount ? t('accountsec.protected.simple') : t('accountsec.unprotected.simple') }}</span>
  </div>
  <StepIntro class="intro" :what="t('accountsec.what.simple')" :next="t('accountsec.next.simple')" />
  <Tabs v-model="tab" :items="tabs" :label="t('security.title')" />
  <component :is="active?.component" v-if="active" :key="active.id" />
</template>

<style scoped>
.banner { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); border: 1px solid; font-weight: 600; margin-bottom: var(--sp-3); }
.banner.good { color: var(--ok); border-color: var(--ok); background: color-mix(in srgb, var(--ok) 8%, var(--surface)); }
.banner.warn { color: var(--warn); border-color: var(--warn); background: color-mix(in srgb, var(--warn) 8%, var(--surface)); }
.intro { margin-bottom: var(--sp-4); }
</style>
