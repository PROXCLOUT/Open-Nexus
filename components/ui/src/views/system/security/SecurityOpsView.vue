<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { Shield, ShieldBan, ShieldAlert } from 'lucide-vue-next'
import PageHeader from '@/components/domain/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'
import WafPanel from '@/components/security/WafPanel.vue'
import IpsPanel from '@/components/security/IpsPanel.vue'
import MalwarePanel from '@/components/security/MalwarePanel.vue'

/** System → Sicherheit: WAF (ModSecurity/Coraza), Einbruchsabwehr (Fail2Ban/CrowdSec) and Virenscan (ClamAV). One page, three routes (`system-security-waf|ips|malware`). */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const TABS = [
  { id: 'waf', route: 'system-security-waf', icon: Shield, component: WafPanel },
  { id: 'ips', route: 'system-security-ips', icon: ShieldBan, component: IpsPanel },
  { id: 'malware', route: 'system-security-malware', icon: ShieldAlert, component: MalwarePanel },
]
const active = computed(() => TABS.find((x) => x.route === route.name) ?? TABS[0])
const items = computed(() => TABS.map((x) => ({ id: x.id, label: t(`secops.tab.${x.id}`), icon: x.icon })))
const tab = computed({
  get: () => active.value.id,
  set: (id: string) => { const next = TABS.find((x) => x.id === id); if (next) void router.push({ name: next.route }) },
})
</script>

<template>
  <PageHeader :title="t('secops.title')" :subtitle="t('secops.subtitle')" />
  <Tabs v-model="tab" :items="items" :label="t('secops.title')" />
  <component :is="active.component" :key="active.id" />
</template>
