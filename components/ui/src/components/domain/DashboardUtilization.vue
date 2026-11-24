<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronRight } from 'lucide-vue-next'
import { api, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { allServices } from '@/api/lists'
import { allSubscriptions } from '@/api/lists'
import UtilizationPanel from './UtilizationPanel.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'

/** Resource graphs for the dashboard: the whole server (all nodes) for operators, the customer's subscriptions for everyone else. */
const { t } = useI18n()
const { can, isOperator } = useAuth()

const nodes = useLoad(() => (isOperator.value ? unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 50 }) } })).then((r) => r.items.map((n) => n.id)).catch(() => []) : Promise.resolve([])))
const subs = useLoad(() => (isOperator.value ? Promise.resolve([]) : allSubscriptions().then((s) => s.map((x) => x.id)).catch(() => [])))
const thresholds = useLoad(() => (can('settings.read') ? unwrap(api.GET('/system/settings/{section}', { params: { path: { section: 'capacity' } } })).catch(() => null) : Promise.resolve(null)))
const sites = useLoad(() => allServices().then((s) => s.filter((x) => x.kind === 'website').slice(0, 8).map((x) => x.id)).catch(() => []))

const scope = computed(() => (isOperator.value ? 'node' : 'subscription'))
const ids = computed(() => (isOperator.value ? nodes.data.value : subs.data.value) ?? [])
const cap = computed(() => thresholds.data.value as { warnAtPct?: number } | null)
</script>

<template>
  <Card v-if="ids.length" :title="t('util.title_dashboard')">
    <template v-if="isOperator && can('system.read')" #actions><Button to="/system/utilization" size="s" variant="ghost" :icon="ChevronRight">{{ t('util.details') }}</Button></template>
    <UtilizationPanel :scope="scope" :ids="ids" :request-ids="sites.data.value ?? []" :warn-at="cap?.warnAtPct ?? 80" :height="170" />
  </Card>
</template>
