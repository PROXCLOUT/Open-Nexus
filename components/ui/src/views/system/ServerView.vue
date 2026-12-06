<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import ServerDomainsPanel from '@/components/domain/ServerDomainsPanel.vue'
import PublicAddressCard from './PublicAddressCard.vue'
import NodeAdmissionPanel from './NodeAdmissionPanel.vue'
import { usePolling } from '@/composables/usePolling'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { useCrumbTitle } from '@/composables/useCrumbs'

/** One server: its public address (mail and DNS need it, web goes through the tunnel) and its connected domains (temporary addresses live below them, ADR-0019). */
const props = defineProps<{ id: string }>()
const { t } = useI18n()

const { data: node, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/nodes/{nodeId}', { params: { path: { nodeId: props.id } } })))
useCrumbTitle(computed(() => node.value?.name))
// while a worker joins the state changes without a click: refresh every few seconds until it is online
usePolling(() => (node.value && ['joining', 'pending_approval'].includes(node.value.status) ? reload() : undefined), 4000)
const allowed = ['domains']
const tab = useTabQuery(computed(() => allowed))
const tabs = computed(() => allowed.map((x) => ({ id: x, label: t(`serverdomains.tab.${x}`) })))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!node" :lines="4" @retry="reload">
    <template v-if="node">
      <PageHeader :title="node.name" :subtitle="t('serverdomains.page_subtitle')">
        <template #status><StatusBadge kind="node" :value="node.status" /><Badge v-if="node.local" tone="info">{{ t('servers.local') }}</Badge></template>
      </PageHeader>
      <NodeAdmissionPanel :node="node" @changed="reload" />
      <div class="addr"><PublicAddressCard :node="node" @saved="(n) => (node = n)" /></div>
      <Tabs v-model="tab" :items="tabs" :label="node.name" />
      <ServerDomainsPanel v-if="tab === 'domains'" :node-id="node.id" />
    </template>
  </LoadState>
</template>

<style scoped>
.addr { margin-bottom: var(--sp-5); }
</style>
