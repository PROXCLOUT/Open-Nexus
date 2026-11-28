<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Play, Square, RotateCw, CornerDownRight } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useJobAction } from '@/composables/useJobAction'
import { useTabQuery } from '@/composables/useTabQuery'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Button from '@/components/ui/Button.vue'
import DomainTable from '@/views/domains/DomainTable.vue'
import ServiceOverview from './ServiceOverview.vue'
import ServiceDeployments from './ServiceDeployments.vue'
import ServiceLogs from './ServiceLogs.vue'
import ServiceEnv from './ServiceEnv.vue'
import ServiceSettings from './ServiceSettings.vue'
import ServicePhp from './ServicePhp.vue'
import ServiceStackMembers from './ServiceStackMembers.vue'
import { hiddenServiceSections, isStackApp, offeredServiceSections, serviceTabs, stackMember } from './serviceSections'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const { run } = useJobAction()

const { data: service, loading, error, reload } = useLoad(() => unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: props.id } } })))
useObjectContext(computed(() => service.value ? {
  name: service.value.name,
  subscriptionId: service.value.subscriptionId,
  trail: [{ type: 'subscription' as const, id: service.value.subscriptionId }, { type: 'project' as const, id: service.value.projectId }, { type: 'environment' as const, id: service.value.environmentId }],
  status: { badge: 'status' as const, kind: 'service', value: service.value.status },
  parent: { type: 'project' as const, id: service.value.projectId },
  hidden: hiddenServiceSections(service.value),
  offers: offeredServiceSections(service.value),
  dots: service.value.status === 'error' ? { overview: 'danger' as const } : undefined,
} : null))

// A stack app ("KIWI") is ONE application for the person: its tabs edit the website and the database it was installed with
const member = (role: 'website' | 'database') => stackMember(service.value, role)?.id ?? null
const website = useLoad(() => { const id = member('website'); return id ? unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: id } } })) : Promise.resolve(null) })
const database = useLoad(() => { const id = member('database'); return id ? unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: id } } })) : Promise.resolve(null) })
const appOf = useLoad(() => { const s = service.value; return s?.stack && s.stack.role !== 'app' ? unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: s.stack.appServiceId } } })).catch(() => null) : Promise.resolve(null) })
function changed() { reload(); void website.reload(); void database.reload() }

// Technical tabs only for technical users in the advanced view; databases have no deployments.
const allowed = computed(() => serviceTabs(service.value, { can, simple: simple.value }))
const tab = useTabQuery(allowed)

/** A service of a local store template runs no workload: no start/stop/restart (the API answers 409 service.no_workload) */
const noWorkload = computed(() => service.value?.kind === 'catalog' && (service.value.catalog?.catalogId ?? '').startsWith('local.'))

function control(action: 'start' | 'stop' | 'restart') {
  const paths = { start: '/services/{serviceId}/start', stop: '/services/{serviceId}/stop', restart: '/services/{serviceId}/restart' } as const
  void run(() => unwrap(api.POST(paths[action], { params: { path: { serviceId: props.id } } })), t(`services.done_${action}`), () => reload())
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!service" :lines="6" @retry="reload">
    <template v-if="service">
      <PageHeader :title="service.name" :subtitle="t(`services.kind_${service.kind}`)">
        <template #status><StatusBadge kind="service" :value="service.status" /></template>
        <template v-if="can('service.control')">
          <Button v-if="service.status === 'stopped'" variant="primary" :icon="Play" @click="control('start')">{{ t('services.start') }}</Button>
          <template v-else-if="(service.status === 'online' || service.status === 'error') && !noWorkload">
            <Button :icon="RotateCw" @click="control('restart')">{{ t('services.restart') }}</Button>
          </template>
        </template>
        <template v-if="can('service.control') && (service.status === 'online' || service.status === 'error') && !noWorkload" #more>
          <Button :icon="Square" @click="control('stop')">{{ t('services.stop') }}</Button>
        </template>
      </PageHeader>
      <p v-if="service.stack && service.stack.role !== 'app'" class="belongs" data-test="stack-member-note">
        <CornerDownRight :size="14" aria-hidden="true" />
        <RouterLink :to="`/services/${service.stack.appServiceId}`">{{ t('services.stack.member_of', { app: appOf.data.value?.name ?? t('services.stack.app') }) }}</RouterLink>
      </p>
      <ServiceStackMembers v-if="isStackApp(service) && tab === 'overview'" :service="service" :website="website.data.value" :database="database.data.value" />
      <template v-if="isStackApp(service)">
        <ServiceOverview v-if="tab === 'overview'" :service="service" @changed="changed" />
        <ServiceLogs v-else-if="tab === 'logs' && website.data.value" :service="website.data.value" />
        <ServiceEnv v-else-if="tab === 'env'" :service="service" />
        <DomainTable v-else-if="tab === 'domains' && website.data.value" :subscription-id="service.subscriptionId" :service-id="website.data.value.id" />
        <ServicePhp v-else-if="tab === 'php' && website.data.value" :service="website.data.value" @changed="changed" />
        <ServiceOverview v-else-if="tab === 'database' && database.data.value" :service="database.data.value" @changed="changed" />
        <ServiceSettings v-else-if="tab === 'settings' && website.data.value" :service="website.data.value" :stack-app="service" @changed="changed" />
        <ServiceSettings v-else-if="tab === 'settings'" :service="service" @changed="changed" />
      </template>
      <ServiceOverview v-else-if="tab === 'overview'" :service="service" @changed="reload" />
      <ServiceDeployments v-else-if="tab === 'deployments'" :service="service" @changed="reload" />
      <ServiceLogs v-else-if="tab === 'logs'" :service="service" />
      <ServiceEnv v-else-if="tab === 'env'" :service="service" />
      <DomainTable v-else-if="tab === 'domains'" :subscription-id="service.subscriptionId" :service-id="service.id" />
      <ServicePhp v-else-if="tab === 'php'" :service="service" @changed="reload" />
      <ServiceSettings v-else-if="tab === 'settings'" :service="service" @changed="reload" />
    </template>
  </LoadState>
</template>

<style scoped>
.belongs { display: flex; gap: var(--sp-2); align-items: center; margin: 0; color: var(--text-2); }
</style>
