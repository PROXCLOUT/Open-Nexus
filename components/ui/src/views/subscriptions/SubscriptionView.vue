<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { PauseCircle, PlayCircle, Server, Layers, Cpu } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { useDialogs } from '@/composables/useDialogs'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import MembersPanel from '@/components/domain/MembersPanel.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Card from '@/components/ui/Card.vue'
import Meter from '@/components/ui/Meter.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import ServiceTable from '@/views/services/ServiceTable.vue'
import DomainTable from '@/views/domains/DomainTable.vue'
import BackupsPanel from '@/views/backups/BackupsPanel.vue'
import SubscriptionAiPanel from '@/views/ai/SubscriptionAiPanel.vue'
import SubscriptionSettings from './SubscriptionSettings.vue'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const { data: sub, loading, error, reload } = useLoad(() => unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: props.id } } })))
useCrumbTitle(computed(() => sub.value?.name))

const allowed = computed(() => [
  'overview', 'services', 'domains', 'backups', 'team',
  ...(can('ai.use') ? ['ai'] : []),
  ...(can('subscription.update', 'subscription.limits', 'subscription.delete') ? ['settings'] : []),
])
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((x) => ({ id: x, label: t(`subscriptions.tab.${x}`) })))

const limitRows = computed(() => {
  const s = sub.value
  if (!s) return []
  return [
    { key: 'cpu', value: s.usage.cpuPercent ?? 0, max: 100, text: `${Math.round(s.usage.cpuPercent ?? 0)} % / ${s.limits.cpu} ${t('limits.cores')}` },
    { key: 'memoryMB', value: s.usage.memoryMB ?? 0, max: s.limits.memoryMB, text: `${s.usage.memoryMB ?? 0} / ${s.limits.memoryMB} MB` },
    { key: 'diskGB', value: s.usage.diskGB ?? 0, max: s.limits.diskGB, text: `${s.usage.diskGB ?? 0} / ${s.limits.diskGB} GB` },
    { key: 'maxServices', value: s.usage.services ?? 0, max: s.limits.maxServices },
    { key: 'maxDomains', value: s.usage.domains ?? 0, max: s.limits.maxDomains },
    { key: 'maxDatabases', value: s.usage.databases ?? 0, max: s.limits.maxDatabases },
  ]
})
const overridden = (key: string) => (sub.value?.limitOverrides as Record<string, number | null | undefined> | undefined)?.[key] != null

function toggle() {
  const s = sub.value
  if (!s) return
  const suspend = s.status !== 'suspended'
  confirmPlan({
    title: suspend ? t('subscriptions.suspend_title', { name: s.name }) : t('subscriptions.resume_title', { name: s.name }),
    request: (confirm) => suspend
      ? api.POST('/subscriptions/{subscriptionId}/suspend', { params: { path: { subscriptionId: s.id } }, body: { confirm } })
      : api.POST('/subscriptions/{subscriptionId}/resume', { params: { path: { subscriptionId: s.id } }, body: { confirm } }),
    onDone: () => { push(suspend ? t('subscriptions.suspended') : t('subscriptions.resumed')); void reload() },
  })
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!sub" :lines="6" @retry="reload">
    <template v-if="sub">
      <PageHeader :title="sub.name" :subtitle="sub.customerName ? t('subscriptions.of_customer', { customer: sub.customerName }) : undefined">
        <template #status><StatusBadge kind="subscription" :value="sub.status" /></template>
        <Button v-if="can('subscription.suspend')" :variant="sub.status === 'suspended' ? 'primary' : 'secondary'" :icon="sub.status === 'suspended' ? PlayCircle : PauseCircle" @click="toggle">
          {{ sub.status === 'suspended' ? t('subscriptions.resume') : t('subscriptions.suspend') }}
        </Button>
        <Button v-if="can('service.manage')" variant="primary" :to="`/services/new?subscription=${sub.id}`">{{ t('services.new') }}</Button>
      </PageHeader>
      <Tabs v-model="tab" :items="tabs" :label="t('subscriptions.title')" />

      <div v-if="tab === 'overview'" class="cols-2">
        <Card :title="simple ? t('subscriptions.usage.simple') : t('subscriptions.usage')">
          <div class="stack">
            <div v-for="r in limitRows" :key="r.key" class="lrow">
              <Meter :label="t(`limits.${r.key}`)" :value="r.value" :max="r.max" :text="r.text" />
              <Badge v-if="overridden(r.key)" tone="info">{{ t('subscriptions.overridden') }}</Badge>
            </div>
          </div>
        </Card>
        <Card :title="t('subscriptions.details')">
          <dl class="kv">
            <dt><Layers :size="14" aria-hidden="true" /> {{ t('subscriptions.plan') }}</dt><dd>{{ sub.planName }}</dd>
            <dt><Server :size="14" aria-hidden="true" /> {{ t('subscriptions.server') }}</dt><dd>{{ sub.nodeName ?? sub.nodeId }}</dd>
            <dt><Cpu :size="14" aria-hidden="true" /> {{ t('subscriptions.isolation') }}</dt><dd>{{ t(`isolation.${sub.isolation}`) }}</dd>
            <dt>{{ t('subscriptions.last_backup') }}</dt><dd>{{ formatDate(sub.usage.lastBackupAt) }}</dd>
            <dt>{{ t('subscriptions.last_restore_test') }}</dt><dd>{{ sub.usage.lastRestoreTestAt ? formatDate(sub.usage.lastRestoreTestAt) : t('common.never') }}</dd>
            <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(sub.createdAt) }}</dd>
          </dl>
        </Card>
      </div>
      <ServiceTable v-else-if="tab === 'services'" :subscription-id="sub.id" />
      <DomainTable v-else-if="tab === 'domains'" :subscription-id="sub.id" />
      <BackupsPanel v-else-if="tab === 'backups'" :subscription-id="sub.id" />
      <MembersPanel v-else-if="tab === 'team'" scope="subscription" :id="sub.id" :can-manage="can('subscription.members.manage')" />
      <SubscriptionAiPanel v-else-if="tab === 'ai'" :subscription-id="sub.id" />
      <SubscriptionSettings v-else-if="tab === 'settings'" :subscription="sub" @changed="reload" />
    </template>
  </LoadState>
</template>

<style scoped>
.lrow { display: grid; gap: var(--sp-1); justify-items: start; }
.lrow > :first-child { width: 100%; }
dl.kv dt { display: flex; gap: 0.35rem; align-items: center; }
</style>
