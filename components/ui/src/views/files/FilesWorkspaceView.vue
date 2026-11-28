<script setup lang="ts">
import { computed, defineAsyncComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { hiddenServiceSections, offeredServiceSections, stackMember } from '@/views/services/serviceSections'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FileManager from '@/components/files/FileManager.vue'
import SftpAccess from '@/views/sftp/SftpAccess.vue'
import { Database } from 'lucide-vue-next'

/**
 * Files, SFTP access and terminal of an environment or of a service (the service root narrows the file scope).
 * One view for the sections `files`, `sftp` and `terminal`; the contextual sidebar links here (`navContext.ts`).
 */
const props = defineProps<{ id: string; scope: 'environment' | 'service'; section: 'files' | 'sftp' | 'terminal' }>()
const { t } = useI18n()
const { can, simple } = useAuth()
const TerminalPanel = defineAsyncComponent(() => import('@/views/terminal/TerminalPanel.vue'))

const { data: env, loading, error, reload } = useLoad(async () => {
  if (props.scope === 'environment') {
    const e = await unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: props.id } } }))
    return { name: e.name, subscriptionId: e.subscriptionId, projectId: e.projectId, environmentId: e.id, serviceId: null as string | null, status: { badge: 'project' as const, kind: 'environment', value: e.status }, database: false, hidden: [] as string[], offers: [] as string[] }
  }
  const s = await unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: props.id } } }))
  // the app of a stack ("KIWI") has no files of its own: files and terminal are those of its website
  const files = stackMember(s, 'website')?.id ?? s.id
  return { name: s.name, subscriptionId: s.subscriptionId, projectId: s.projectId, environmentId: s.environmentId, serviceId: files as string | null, status: { badge: 'status' as const, kind: 'service', value: s.status }, database: s.kind === 'database', hidden: hiddenServiceSections(s), offers: offeredServiceSections(s) }
})

useObjectContext(computed(() => env.value ? {
  name: env.value.name,
  status: env.value.status,
  subscriptionId: env.value.subscriptionId,
  trail: props.scope === 'environment'
    ? [{ type: 'subscription' as const, id: env.value.subscriptionId }, { type: 'project' as const, id: env.value.projectId }]
    : [{ type: 'subscription' as const, id: env.value.subscriptionId }, { type: 'project' as const, id: env.value.projectId }, { type: 'environment' as const, id: env.value.environmentId }],
  crumbSection: `${props.scope === 'environment' ? 'environment' : 'services'}.tab.${props.section}`,
  parent: { type: 'project' as const, id: env.value.projectId },
  hidden: env.value.hidden,
  offers: env.value.offers,
} : null))

const fileScope = computed(() => ({ environmentId: env.value?.environmentId ?? '', serviceId: env.value?.serviceId }))
const title = computed(() => t(`files.page.${props.section}${simple.value ? '.simple' : ''}`))
const subtitle = computed(() => t(`files.page.${props.section}_sub${simple.value ? '.simple' : ''}`))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!env" :lines="6" @retry="reload">
    <template v-if="env">
      <PageHeader :title="title" :subtitle="subtitle" />
      <EmptyState v-if="env.database" :icon="Database" :title="t('files.database_title')" :text="t('files.database_text')" />
      <FileManager v-else-if="section === 'files'" :scope="fileScope" :can-write="can('files.write')" />
      <SftpAccess v-else-if="section === 'sftp'" :environment-id="env.environmentId" />
      <TerminalPanel v-else :environment-id="env.environmentId" :service-id="env.serviceId" :can-use="can('terminal.use')" />
    </template>
  </LoadState>
</template>
