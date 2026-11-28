<script setup lang="ts">
import { computed, type Component } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Rocket, ShieldCheck, Trash2, Undo2, Flame, Copy, Skull } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useObjectContext } from '@/composables/useObjectContext'
import { useTabQuery } from '@/composables/useTabQuery'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import ProjectBadge from '@/components/domain/ProjectBadge.vue'
import EgressEditor from '@/components/domain/EgressEditor.vue'
import EnvironmentPromoteDialog from '@/components/domain/EnvironmentPromoteDialog.vue'
import ComposeCheckDialog from '@/components/domain/ComposeCheckDialog.vue'
import EnvironmentCreateDialog from '@/components/domain/EnvironmentCreateDialog.vue'
import Card from '@/components/ui/Card.vue'
import MalwareSiteCard from '@/components/security/malware/MalwareSiteCard.vue'
import Button from '@/components/ui/Button.vue'
import ServiceTable from '@/views/services/ServiceTable.vue'
import DomainTable from '@/views/domains/DomainTable.vue'
import BackupsPanel from '@/views/backups/BackupsPanel.vue'
import EnvironmentVariables from './EnvironmentVariables.vue'
import EnvironmentSettings from './EnvironmentSettings.vue'
import { useEnvironmentActions } from './useEnvironmentActions'

const props = defineProps<{ id: string }>()
const { t } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()

const { data: env, loading, error, reload } = useLoad(() => unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: props.id } } })))
useObjectContext(computed(() => env.value ? {
  name: env.value.name,
  subscriptionId: env.value.subscriptionId,
  trail: [{ type: 'subscription' as const, id: env.value.subscriptionId }, { type: 'project' as const, id: env.value.projectId }],
  status: { badge: 'project' as const, kind: 'environment', value: env.value.status },
  parent: { type: 'project' as const, id: env.value.projectId },
} : null))
const { promoting, checking, creating, remove, undelete, purge, purgeNow } = useEnvironmentActions(() => { void reload() })

const manage = computed(() => can('project.manage'))
const TABS: { id: string; show: () => boolean; component?: Component; props: () => Record<string, unknown> }[] = [
  { id: 'overview', show: () => true, props: () => ({}) },
  { id: 'services', show: () => can('service.read'), component: ServiceTable, props: () => ({ projectId: env.value?.projectId, environmentId: props.id }) },
  { id: 'domains', show: () => can('domain.read'), component: DomainTable, props: () => ({ projectId: env.value?.projectId, environmentId: props.id }) },
  { id: 'backups', show: () => can('backup.read'), component: BackupsPanel, props: () => ({ projectId: env.value?.projectId, environmentId: props.id }) },
  { id: 'variables', show: () => !simple.value && can('service.env.read'), component: EnvironmentVariables, props: () => ({ environmentId: props.id }) },
  { id: 'settings', show: () => true, component: EnvironmentSettings, props: () => ({ env: env.value, onChanged: () => { void reload() } }) },
  { id: 'egress', show: () => !simple.value, component: EgressEditor, props: () => ({ scope: 'environment', id: props.id, canManage: manage.value }) },
]
const allowed = computed(() => TABS.filter((x) => x.show()).map((x) => x.id))
const tab = useTabQuery(allowed)
const active = computed(() => TABS.find((x) => x.id === tab.value))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!env" :lines="5" @retry="reload">
    <template v-if="env">
      <PageHeader :title="env.name" :subtitle="simple ? t(`environment.kind_text.${env.kind}.simple`) : t(`environment.kind_text.${env.kind}`)">
        <template #status><ProjectBadge family="kind" :value="env.kind" /><ProjectBadge family="environment" :value="env.status" /></template>
        <template #meta>
          <dl class="facts">
            <div><dt>{{ t('environment.project') }}</dt><dd><RouterLink :to="`/projects/${env.projectId}?tab=environments`">{{ t('environment.back_to_project') }}</RouterLink></dd></div>
            <div v-if="env.branch"><dt>{{ t('environment.branch') }}</dt><dd>{{ env.branch }}</dd></div>
            <div v-if="env.expiresAt"><dt>{{ t('environment.expires_label') }}</dt><dd>{{ formatDate(env.expiresAt) }}</dd></div>
            <div v-if="!simple"><dt>{{ t('environment.cell') }}</dt><dd><code>{{ env.cellId }}</code></dd></div>
          </dl>
        </template>
        <template v-if="manage">
          <Button v-if="env.kind === 'production' && env.status === 'active'" :icon="Copy" @click="creating = true">{{ t('environment.create_staging') }}</Button>
          <Button v-if="env.kind === 'staging' && env.status === 'active'" variant="primary" :icon="Rocket" @click="promoting = env">{{ t('environment.promote') }}</Button>
          <Button :icon="ShieldCheck" variant="ghost" @click="checking = env">{{ t('environment.compose_check') }}</Button>
          <template v-if="env.status === 'pending_deletion'">
            <Button :icon="Undo2" @click="undelete(env)">{{ t('environment.undelete') }}</Button>
            <Button v-if="can('project.delete')" variant="danger" :icon="Flame" @click="purge(env)">{{ t('environment.purge') }}</Button>
            <Button v-if="can('system.purge') && env.kind !== 'production'" variant="danger" :icon="Skull" @click="purgeNow(env)">{{ t('purge.now') }}</Button>
          </template>
          <Button v-else-if="env.kind !== 'production'" variant="ghost" :icon="Trash2" @click="remove(env)">{{ t('common.delete') }}</Button>
        </template>
      </PageHeader>
      <div v-if="tab === 'overview'" class="layout-side">
        <Card :title="t('environment.limits')">
          <dl class="kv">
            <dt>{{ t('limits.cpu') }}</dt><dd>{{ env.limits.cpu }} {{ t('limits.cores') }}</dd>
            <dt>{{ t('limits.memoryMB') }}</dt><dd>{{ env.limits.memoryMB }} {{ 'MB' }}</dd>
            <dt>{{ t('limits.diskGB') }}</dt><dd>{{ env.limits.diskGB }} {{ 'GB' }}</dd>
          </dl>
        </Card>
        <Card :title="t('environment.details')">
          <dl class="kv">
            <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(env.createdAt) }}</dd>
            <template v-if="env.purgeAfter"><dt>{{ t('environment.purge_label') }}</dt><dd>{{ formatDate(env.purgeAfter) }}</dd></template>
          </dl>
        </Card>
        <MalwareSiteCard :environment-id="id" :environment-name="env.name" />
      </div>
      <component :is="active.component" v-else-if="active?.component" :key="active.id" v-bind="active.props()" />
      <EnvironmentCreateDialog v-if="creating" :project-id="env.projectId" @close="creating = false" @created="router.push(`/projects/${env.projectId}?tab=environments`)" />
      <EnvironmentPromoteDialog v-if="promoting" :environment-id="promoting.id" :name="promoting.name" @close="promoting = null" @done="reload" />
      <ComposeCheckDialog v-if="checking" :environment-id="checking.id" @close="checking = null" />
    </template>
  </LoadState>
</template>
