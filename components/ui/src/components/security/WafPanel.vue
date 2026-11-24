<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { Gauge, ListTree, FileCode2, ScrollText, Globe } from 'lucide-vue-next'
import Tabs from '@/components/ui/Tabs.vue'
import WafOverview from './waf/WafOverview.vue'
import WafRuleCatalog from './waf/WafRuleCatalog.vue'
import WafCustomRules from './waf/WafCustomRules.vue'
import WafEvents from './waf/WafEvents.vue'
import WafSites from './waf/WafSites.vue'

/** Web firewall (Coraza + OWASP CRS, known as "ModSecurity"): overview and settings, rule catalog, own rules, events and websites. Sub area in `?sub=`. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const SUBS = [
  { id: 'overview', icon: Gauge, component: WafOverview },
  { id: 'catalog', icon: ListTree, component: WafRuleCatalog },
  { id: 'rules', icon: FileCode2, component: WafCustomRules },
  { id: 'events', icon: ScrollText, component: WafEvents },
  { id: 'sites', icon: Globe, component: WafSites },
]
const active = computed(() => SUBS.find((s) => s.id === route.query.sub) ?? SUBS[0])
const items = computed(() => SUBS.map((s) => ({ id: s.id, label: t(`secwaf.sub.${s.id}`), icon: s.icon })))
const sub = computed({
  get: () => active.value.id,
  set: (id: string) => { void router.replace({ query: { ...route.query, sub: id } }) },
})
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('secwaf.intro') }}</p>
    <Tabs v-model="sub" :items="items" :label="t('secwaf.sub.label')" />
    <component :is="active.component" :key="active.id" />
  </div>
</template>
