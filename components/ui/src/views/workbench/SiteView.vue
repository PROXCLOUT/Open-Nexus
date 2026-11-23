<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad, type ConfirmRequest } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/Badge.vue'
import Button from '@/components/Button.vue'
import Advanced from '@/components/Advanced.vue'
import PlanConfirm from '@/components/PlanConfirm.vue'
import JobProgress from '@/components/JobProgress.vue'
import LogViewer from '@/components/LogViewer.vue'

const props = defineProps<{ siteId: string }>()
const { t, d } = useI18n()
const router = useRouter()
const { push } = useToasts()

const path = () => ({ params: { path: { siteId: props.siteId } } })
const site = useLoad(() => unwrap(api.GET('/sites/{siteId}', path())))
const deployments = useLoad(() => unwrap(api.GET('/sites/{siteId}/deployments', path())))
usePolling(() => Promise.all([site.reload(), deployments.reload()]), 5000)

const siteTone = { online: 'ok', deploying: 'info', stopped: 'warn', error: 'danger' } as const
const depTone = { queued: 'neutral', running: 'info', succeeded: 'ok', failed: 'danger', rolled_back: 'warn' } as const

const deployJob = ref('')
const error = ref('')
async function deploy() {
  error.value = ''
  try { deployJob.value = (await unwrap(api.POST('/sites/{siteId}/deployments', { ...path(), body: {} }))).id } catch (e) { error.value = errorMessage(e) }
}
function deployDone() {
  deployJob.value = ''
  void site.reload()
  void deployments.reload()
}

type Pending = { title: string; request: ConfirmRequest; done: () => void }
const pending = ref<Pending>()
const rollback = (deploymentId: string) => {
  pending.value = {
    title: t('workbench.site.rollback_title'),
    request: (confirm) => api.POST('/sites/{siteId}/rollback', { ...path(), body: { confirm, deploymentId } }),
    done: deployDone,
  }
}
const deleteSite = () => {
  pending.value = {
    title: t('workbench.site.delete_title'),
    request: (confirm) => api.DELETE('/sites/{siteId}', { ...path(), body: { confirm } }),
    done: () => { void router.push('/workbench') },
  }
}
function onPlanDone() { pending.value?.done(); push(t('common.done')) }
</script>

<template>
  <p v-if="site.loading.value" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="site.error.value" role="alert" class="error">{{ site.error.value }}</p>
  <template v-else-if="site.data.value">
    <div class="row between">
      <h1>{{ site.data.value.name }} <Badge :tone="siteTone[site.data.value.status]">{{ t(`site.status.${site.data.value.status}`) }}</Badge></h1>
      <RouterLink :to="`/workbench/projects/${site.data.value.projectId}`">{{ t('workbench.site.back') }}</RouterLink>
    </div>
    <p class="muted"><span class="mono">{{ site.data.value.runtime }}</span>
      <template v-if="site.data.value.branch"> · <span class="mono">{{ site.data.value.branch }}</span></template>
      <template v-if="site.data.value.url"> · <a :href="site.data.value.url" target="_blank" rel="noopener noreferrer">{{ site.data.value.url }}</a></template>
    </p>

    <section class="stack" aria-labelledby="h-dep">
      <div class="row between">
        <h2 id="h-dep">{{ t('workbench.site.deployments') }}</h2>
        <Button variant="primary" :disabled="!!deployJob" @click="deploy">{{ t('workbench.site.deploy') }}</Button>
      </div>
      <p v-if="error" class="error" role="alert">{{ error }}</p>
      <JobProgress v-if="deployJob" :job-id="deployJob" @done="deployDone" />
      <div class="table-wrap card">
        <table>
          <thead><tr><th>{{ t('workbench.site.revision') }}</th><th>{{ t('common.status') }}</th><th>{{ t('common.created') }}</th><th /></tr></thead>
          <tbody>
            <tr v-for="dep in deployments.data.value" :key="dep.id">
              <td class="mono">{{ dep.revision?.slice(0, 8) ?? dep.ref ?? dep.id }}</td>
              <td><Badge :tone="depTone[dep.status]">{{ t(`deployment.status.${dep.status}`) }}</Badge><Badge v-if="dep.id === site.data.value.currentDeploymentId" tone="ok">{{ t('workbench.site.current') }}</Badge></td>
              <td>{{ d(new Date(dep.createdAt), 'long') }}</td>
              <td><Button v-if="dep.status === 'succeeded' && dep.id !== site.data.value.currentDeploymentId" @click="rollback(dep.id)">{{ t('workbench.site.rollback') }}</Button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="stack" aria-labelledby="h-logs">
      <h2 id="h-logs">{{ t('workbench.logs.title') }}</h2>
      <LogViewer :site-id="siteId" />
    </section>

    <Advanced>
      <dl class="card">
        <dt>{{ t('common.id') }}</dt><dd class="mono">{{ site.data.value.id }}</dd>
        <dt>{{ t('workbench.project.git_url') }}</dt><dd class="mono">{{ site.data.value.gitUrl ?? t('common.none') }}</dd>
      </dl>
      <div class="card danger stack">
        <h2>{{ t('workbench.project.danger') }}</h2>
        <div class="row"><Button variant="danger" @click="deleteSite">{{ t('workbench.site.delete') }}</Button></div>
      </div>
    </Advanced>
  </template>

  <PlanConfirm v-if="pending" :title="pending.title" :request="pending.request" @close="pending = undefined" @done="onPlanDone" />
</template>

<style scoped>
.error { color: var(--danger); }
h1 { display: flex; gap: .75rem; align-items: center; flex-wrap: wrap; margin: 0; }
dt { color: var(--muted); font-size: .85em; }
dd { margin: 0 0 .5rem; }
td .badge + .badge { margin-left: .4rem; }
</style>
