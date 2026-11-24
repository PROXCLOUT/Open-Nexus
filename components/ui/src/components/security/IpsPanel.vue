<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { LayoutDashboard, ShieldAlert, Ban, ShieldCheck, Settings } from 'lucide-vue-next'
import Tabs from '@/components/ui/Tabs.vue'
import IpsOverview from './ips/IpsOverview.vue'
import IpsJails from './ips/IpsJails.vue'
import IpsDecisions from './ips/IpsDecisions.vue'
import IpsAllowlist from './ips/IpsAllowlist.vue'
import IpsSettings from './ips/IpsSettings.vue'

/** Einbruchsabwehr (Fail2Ban jails / CrowdSec scenarios): subsections selected by `?sub=`. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const SUBS = [
  { id: 'overview', icon: LayoutDashboard, component: IpsOverview },
  { id: 'jails', icon: ShieldAlert, component: IpsJails },
  { id: 'bans', icon: Ban, component: IpsDecisions },
  { id: 'trusted', icon: ShieldCheck, component: IpsAllowlist },
  { id: 'settings', icon: Settings, component: IpsSettings },
]
const active = computed(() => SUBS.find((x) => x.id === route.query.sub) ?? SUBS[0])
const items = computed(() => SUBS.map((x) => ({ id: x.id, label: t(`secips.sub.${x.id}`), icon: x.icon })))
const sub = computed({
  get: () => active.value.id,
  set: (id: string) => { void router.replace({ query: { ...route.query, sub: id } }) },
})
</script>

<template>
  <div class="stack">
    <Tabs v-model="sub" :items="items" :label="t('secips.title')" />
    <component :is="active.component" :key="active.id" />
  </div>
</template>
