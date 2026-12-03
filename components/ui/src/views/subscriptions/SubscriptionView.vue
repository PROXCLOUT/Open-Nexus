<script setup lang="ts">
import { computed, ref, type Component } from 'vue'
import { useI18n } from 'vue-i18n'
import { PauseCircle, PlayCircle, RotateCcw } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useDialogs } from '@/composables/useDialogs'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { useJobAction } from '@/composables/useJobAction'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import MembersPanel from '@/components/domain/MembersPanel.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Card from '@/components/ui/Card.vue'
import Meter from '@/components/ui/Meter.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import PendingDeletionNote from '@/components/domain/PendingDeletionNote.vue'
import ServiceTable from '@/views/services/ServiceTable.vue'
import ProjectsView from '@/views/projects/ProjectsView.vue'
import DomainTable from '@/views/domains/DomainTable.vue'
import BackupsPanel from '@/views/backups/BackupsPanel.vue'
import SubscriptionAiPanel from '@/views/ai/SubscriptionAiPanel.vue'
import SubscriptionSettings from './SubscriptionSettings.vue'
import SubscriptionTree from '@/views/structure/SubscriptionTree.vue'
import FilesHierarchy from '@/views/files/FilesHierarchy.vue'
import SubscriptionSsh from '@/views/sftp/SubscriptionSsh.vue'
import { accessAllowed } from '@/utils/access'
import UpdatePolicyForm from '@/views/software/UpdatePolicyForm.vue'
import ImpersonateButton from '@/components/domain/ImpersonateButton.vue'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can, simple, isOperator } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()
const { run } = useJobAction()

const { data: sub, loading, error, reload } = useLoad(() => unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: props.id } } })))
useObjectContext(computed(() => sub.value ? {
  name: sub.value.name,
  subscriptionId: sub.value.id,
  trail: [],
  status: { badge: 'status' as const, kind: 'subscription', value: sub.value.status },
  parent: sub.value.customerId ? { type: 'customer' as const, id: sub.value.customerId, name: sub.value.customerName } : undefined,
  counts: { projects: sub.value.projectCount, services: sub.value.usage.services ?? 0, domains: sub.value.usage.domains ?? 0 },
} : null))

// Tab configuration: add an entry (and a `subscriptions.tab.<id>` text) to add a tab. `overview` is rendered inline below.
const TABS: { id: string; show: () => boolean; component?: Component; props: () => Record<string, unknown> }[] = [
  { id: 'overview', show: () => true, props: () => ({}) },
  { id: 'projects', show: () => can('project.read'), component: ProjectsView, props: () => ({ subscriptionId: sub.value?.id }) },
  { id: 'services', show: () => true, component: ServiceTable, props: () => ({ subscriptionId: sub.value?.id }) },
  { id: 'domains', show: () => true, component: DomainTable, props: () => ({ subscriptionId: sub.value?.id }) },
  { id: 'backups', show: () => true, component: BackupsPanel, props: () => ({ subscriptionId: sub.value?.id }) },
  { id: 'files', show: () => can('files.read') && accessAllowed(sub.value?.access, 'files', isOperator.value), component: FilesHierarchy, props: () => ({ subscriptionId: sub.value?.id }) },
  { id: 'ssh', show: () => can('ssh.read') && accessAllowed(sub.value?.access, 'ssh', isOperator.value), component: SubscriptionSsh, props: () => ({ subscriptionId: sub.value?.id, access: sub.value?.access }) },
  { id: 'team', show: () => true, component: MembersPanel, props: () => ({ scope: 'subscription', id: sub.value?.id, canManage: can('subscription.members.manage') }) },
  { id: 'ai', show: () => can('ai.use'), component: SubscriptionAiPanel, props: () => ({ subscriptionId: sub.value?.id }) },
  { id: 'updates', show: () => can('software.read'), component: UpdatePolicyForm, props: () => ({ scope: 'subscription', id: sub.value?.id }) },
  { id: 'settings', show: () => can('subscription.update', 'subscription.limits', 'subscription.delete'), component: SubscriptionSettings, props: () => ({ subscription: sub.value, onChanged: reload }) },
]
const allowed = computed(() => TABS.filter((x) => x.show()).map((x) => x.id))
const activeTab = computed(() => TABS.find((x) => x.id === tab.value))
const tab = useTabQuery(allowed)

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

/** Failed or stuck provisioning (the job was lost): the server decides (`canRetryProvision`); the job is followed like other actions. */
const retrying = ref(false)
async function retryProvision() {
  const s = sub.value
  if (!s || retrying.value) return
  retrying.value = true
  try {
    await run(() => unwrap(api.POST('/subscriptions/{subscriptionId}/retry-provision', { params: { path: { subscriptionId: s.id } } })), t('subscriptions.provision_done'), () => void reload())
  } finally { retrying.value = false }
  void reload()
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!sub" :lines="6" @retry="reload">
    <template v-if="sub">
      <PageHeader :title="sub.name" :subtitle="sub.customerName ? t('subscriptions.of_customer', { customer: sub.customerName }) : undefined">
        <template #status><StatusBadge kind="subscription" :value="sub.status" /></template>
        <template #meta>
          <dl class="facts">
            <div><dt>{{ t('subscriptions.plan') }}</dt><dd>{{ sub.planName }}</dd></div>
            <div><dt>{{ t('subscriptions.projects') }}</dt><dd>{{ sub.projectCount }}</dd></div>
            <div><dt>{{ t('subscriptions.isolation') }}</dt><dd>{{ t(`isolation.${sub.isolation}`) }}</dd></div>
            <div><dt>{{ t('subscriptions.last_backup') }}</dt><dd>{{ formatDate(sub.usage.lastBackupAt, 'short') }}</dd></div>
          </dl>
        </template>
        <Button v-if="can('service.manage')" variant="primary" :to="`/services/new?subscription=${sub.id}`">{{ t('services.new') }}</Button>
        <template #more>
          <ImpersonateButton :customer-id="sub.customerId" />
          <Button v-if="can('subscription.suspend')" :variant="sub.status === 'suspended' ? 'primary' : 'secondary'" :icon="sub.status === 'suspended' ? PlayCircle : PauseCircle" @click="toggle">
            {{ sub.status === 'suspended' ? t('subscriptions.resume') : t('subscriptions.suspend') }}
          </Button>
        </template>
      </PageHeader>

      <Card v-if="sub.canRetryProvision && can('subscription.create')" tone="danger" :title="sub.provisionStuck ? t('subscriptions.provision_stuck') : t('subscriptions.provision_failed')" data-test="provision-retry">
        <p class="muted">{{ t('subscriptions.provision_hint') }}</p>
        <Button variant="primary" :icon="RotateCcw" :disabled="retrying" @click="retryProvision">{{ t('subscriptions.provision_retry') }}</Button>
      </Card>

      <div v-if="tab === 'overview'" class="layout-side">
        <Card :title="simple ? t('subscriptions.usage.simple') : t('subscriptions.usage')">
          <div class="stack">
            <div v-for="r in limitRows" :key="r.key" class="lrow">
              <Meter :label="t(`limits.${r.key}`)" :value="r.value" :max="r.max" :text="r.text" />
              <Badge v-if="overridden(r.key)" tone="info">{{ t('subscriptions.overridden') }}</Badge>
            </div>
          </div>
          <PendingDeletionNote :usage="sub.usage" />
        </Card>
        <div class="stack">
        <Card :title="t('structure.title')">
          <SubscriptionTree :subscription-id="sub.id" :subscription-name="sub.name" />
        </Card>
        <Card :title="t('subscriptions.details')">
          <dl class="kv">
            <dt>{{ t('subscriptions.last_restore_test') }}</dt><dd>{{ sub.usage.lastRestoreTestAt ? formatDate(sub.usage.lastRestoreTestAt) : t('common.never') }}</dd>
            <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(sub.createdAt) }}</dd>
          </dl>
        </Card>
        </div>
      </div>
      <component :is="activeTab.component" v-else-if="activeTab?.component" :key="activeTab.id" v-bind="activeTab.props()" />
    </template>
  </LoadState>
</template>

<style scoped>
/* Hierarchy: customer > subscription > services / domains, every node navigates. */
.tree { display: grid; gap: var(--sp-2); }
.tree li { position: relative; }
.tree .l1 { padding-left: var(--sp-5); }
.tree .l2 { padding-left: calc(var(--sp-5) * 2); }
.tree .l1::before, .tree .l2::before { content: ''; position: absolute; left: calc(var(--sp-5) - 0.75rem); top: -0.6rem; height: 1.6rem; width: 0.6rem; border-left: 2px solid var(--border-strong); border-bottom: 2px solid var(--border-strong); border-bottom-left-radius: 6px; }
.tree .l2::before { left: calc(var(--sp-5) * 2 - 0.75rem); }
.node { display: flex; align-items: center; gap: var(--sp-2); min-height: 2.25rem; padding: 0 var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); text-decoration: none; font-weight: 600; transition: border-color var(--ease), background var(--ease); }
a.node:hover { border-color: var(--accent); background: var(--accent-soft); }
.node.here { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); }
.n { margin-left: auto; background: var(--surface-3); border-radius: 999px; padding: 0 0.5rem; font-size: var(--fs-xs); font-variant-numeric: tabular-nums; }
.lrow { display: grid; gap: var(--sp-1); justify-items: start; }
.lrow > :first-child { width: 100%; }
dl.kv dt { display: flex; gap: 0.35rem; align-items: center; }
</style>
