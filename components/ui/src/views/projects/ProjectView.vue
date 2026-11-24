<script setup lang="ts">
import { computed, type Component } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { ShieldAlert, Hourglass, Layers } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useTabQuery } from '@/composables/useTabQuery'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import ProjectBadge from '@/components/domain/ProjectBadge.vue'
import EnvironmentList from '@/components/domain/EnvironmentList.vue'
import EgressEditor from '@/components/domain/EgressEditor.vue'
import Card from '@/components/ui/Card.vue'
import Meter from '@/components/ui/Meter.vue'
import ServiceTable from '@/views/services/ServiceTable.vue'
import DomainTable from '@/views/domains/DomainTable.vue'
import BackupsPanel from '@/views/backups/BackupsPanel.vue'
import ProjectExtensions from './ProjectExtensions.vue'
import ProjectSettings from './ProjectSettings.vue'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()

const { data: project, loading, error, reload } = useLoad(() => unwrap(api.GET('/projects/{projectId}', { params: { path: { projectId: props.id } } })))
useObjectContext(computed(() => project.value ? {
  name: project.value.name,
  subscriptionId: project.value.subscriptionId,
  trail: [{ type: 'subscription' as const, id: project.value.subscriptionId }],
  status: { badge: 'project' as const, kind: 'project', value: project.value.status },
  parent: { type: 'subscription' as const, id: project.value.subscriptionId, name: project.value.subscriptionName ?? undefined },
  counts: { environments: project.value.environmentCount, services: project.value.usage?.services ?? 0, domains: project.value.usage?.domains ?? 0 },
  dots: project.value.quarantineId ? { settings: 'danger' as const } : undefined,
} : null))

const deleted = computed(() => project.value?.status === 'pending_deletion')
// Services, domains and backups embed the shared lists, filtered to this project (`projectId`).
const TABS: { id: string; show: () => boolean; component?: Component; props: () => Record<string, unknown> }[] = [
  { id: 'overview', show: () => true, props: () => ({}) },
  { id: 'environments', show: () => true, component: EnvironmentList, props: () => ({ projectId: props.id, projectDeleted: deleted.value }) },
  { id: 'services', show: () => can('service.read'), component: ServiceTable, props: () => ({ projectId: props.id }) },
  { id: 'domains', show: () => can('domain.read'), component: DomainTable, props: () => ({ projectId: props.id }) },
  { id: 'backups', show: () => can('backup.read'), component: BackupsPanel, props: () => ({ projectId: props.id }) },
  { id: 'extensions', show: () => can('extension.read', 'extension.manage'), component: ProjectExtensions, props: () => ({ projectId: props.id }) },
  { id: 'egress', show: () => !simple.value && can('project.read'), component: EgressEditor, props: () => ({ scope: 'project', id: props.id, canManage: can('project.manage') && !deleted.value }) },
  { id: 'settings', show: () => can('project.manage', 'project.move', 'project.delete'), component: ProjectSettings, props: () => ({ project: project.value, onChanged: reload, onDeleted: () => { void router.push('/projects') } }) },
]
const allowed = computed(() => TABS.filter((x) => x.show()).map((x) => x.id))
const tab = useTabQuery(allowed)
const active = computed(() => TABS.find((x) => x.id === tab.value))

const limitRows = computed(() => {
  const p = project.value
  if (!p) return []
  const u = p.usage ?? {}
  return [
    { key: 'memoryMB', value: u.memoryMB ?? 0, max: p.limits.memoryMB, text: `${u.memoryMB ?? 0} / ${p.limits.memoryMB} MB` },
    { key: 'diskGB', value: u.diskGB ?? 0, max: p.limits.diskGB, text: `${u.diskGB ?? 0} / ${p.limits.diskGB} GB` },
    { key: 'maxServices', value: u.services ?? 0, max: p.limits.maxServices },
    { key: 'maxDomains', value: u.domains ?? 0, max: p.limits.maxDomains },
  ]
})
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!project" :lines="6" @retry="reload">
    <template v-if="project">
      <PageHeader :title="project.name" :subtitle="simple ? t('projects.subtitle.simple') : t('projects.of_subscription', { subscription: project.subscriptionName ?? '' })">
        <template #status><ProjectBadge family="project" :value="project.status" /></template>
        <template #meta>
          <dl class="facts">
            <div v-if="project.customerName"><dt>{{ t('projects.customer') }}</dt><dd>{{ project.customerName }}</dd></div>
            <div><dt>{{ t('projects.subscription') }}</dt><dd><RouterLink :to="`/subscriptions/${project.subscriptionId}`">{{ project.subscriptionName ?? project.subscriptionId }}</RouterLink></dd></div>
            <div v-if="!simple"><dt>{{ t('projects.server') }}</dt><dd>{{ project.nodeName ?? project.nodeId }}</dd></div>
            <div><dt>{{ t('projects.environments') }}</dt><dd>{{ project.environmentCount }}</dd></div>
          </dl>
        </template>
      </PageHeader>

      <p v-if="project.quarantineId" class="banner danger" role="alert">
        <ShieldAlert :size="18" aria-hidden="true" /> {{ simple ? t('project.quarantined.simple') : t('project.quarantined') }}
        <RouterLink v-if="can('security.read')" :to="`/security/quarantines/${project.quarantineId}`">{{ t('project.quarantine_open') }}</RouterLink>
      </p>
      <p v-if="deleted" class="banner warn" role="status">
        <Hourglass :size="18" aria-hidden="true" /> {{ t('project.pending_text', { date: project.purgeAfter ? formatDate(project.purgeAfter) : '' }) }}
        <RouterLink :to="{ query: { tab: 'settings' } }">{{ t('project.pending_open') }}</RouterLink>
      </p>


      <div v-if="tab === 'overview'" class="layout-side">
        <Card :title="simple ? t('subscriptions.usage.simple') : t('subscriptions.usage')">
          <div class="stack"><Meter v-for="r in limitRows" :key="r.key" :label="t(`limits.${r.key}`)" :value="r.value" :max="r.max" :text="r.text" /></div>
        </Card>
        <div class="stack">
          <Card :title="t('projects.security')">
            <dl class="kv">
              <dt>{{ t('subscriptions.isolation') }}</dt><dd>{{ t(`isolation.${project.isolation}`) }}</dd>
              <dt>{{ t('projects.quarantine') }}</dt><dd>{{ project.quarantineId ? t('projects.quarantine_active') : t('projects.quarantine_none') }}</dd>
              <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(project.createdAt) }}</dd>
            </dl>
          </Card>
          <Card :title="t('projects.environments')">
            <p class="row"><Layers :size="16" aria-hidden="true" /> {{ t(project.environmentCount === 1 ? 'projects.environments_count_one' : 'projects.environments_count', { count: project.environmentCount }) }}</p>
            <RouterLink :to="{ query: { tab: 'environments' } }">{{ t('projects.open_environments') }}</RouterLink>
          </Card>
        </div>
      </div>
      <component :is="active.component" v-else-if="active?.component" :key="active.id" v-bind="active.props()" />
    </template>
  </LoadState>
</template>

<style scoped>
.banner { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0 0 var(--sp-3); padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); font-weight: 600; }
.banner.danger { color: var(--danger); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); border: 1px solid var(--danger); }
.banner.warn { color: var(--warn); background: color-mix(in srgb, var(--warn) 8%, var(--surface)); border: 1px solid var(--warn); }
</style>
