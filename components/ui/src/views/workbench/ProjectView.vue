<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api, unwrap, errorMessage, useLoad, type ConfirmRequest } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Badge from '@/components/Badge.vue'
import Button from '@/components/Button.vue'
import Field from '@/components/Field.vue'
import EmptyState from '@/components/EmptyState.vue'
import Advanced from '@/components/Advanced.vue'
import PlanConfirm from '@/components/PlanConfirm.vue'
import WebhookManager from '@/components/WebhookManager.vue'
import { useAuth } from '@/composables/useAuth'
import JobProgress from '@/components/JobProgress.vue'
import type { Runtime } from '@/api/types'

const props = defineProps<{ projectId: string }>()
const { t, d } = useI18n()
const router = useRouter()
const { me } = useAuth()
// Webhooks need project admin rights (capability project.manage)
const canManage = computed(() => ['owner', 'admin'].includes(me.value?.memberships.find((m) => m.projectId === props.projectId)?.role ?? ''))
const { push } = useToasts()

const path = () => ({ params: { path: { projectId: props.projectId } } })
const { data: project, error, loading } = useLoad(() => unwrap(api.GET('/projects/{projectId}', path())))
const sites = useLoad(() => unwrap(api.GET('/projects/{projectId}/sites', path())))
const snapshots = useLoad(() => unwrap(api.GET('/projects/{projectId}/snapshots', path())))
const domains = useLoad(() => unwrap(api.GET('/projects/{projectId}/domains', path())))
const jobs = useLoad(() => unwrap(api.GET('/jobs', { params: { query: { projectId: props.projectId } } })))

const siteTone = { online: 'ok', deploying: 'info', stopped: 'warn', error: 'danger' } as const
const certTone = { pending: 'info', active: 'ok', failed: 'danger' } as const
const verifyTone = { pending: 'info', verified: 'ok', failed: 'danger' } as const
const jobTone = { queued: 'neutral', running: 'info', succeeded: 'ok', failed: 'danger' } as const

// Forms
const siteForm = ref({ name: '', runtime: 'php' as Runtime, gitUrl: '', branch: 'main' })
const domainForm = ref({ hostname: '', siteId: '' })
const formError = ref('')

async function submit(action: () => Promise<unknown>, after: () => Promise<unknown> | void) {
  formError.value = ''
  try { await action(); await after() } catch (e) { formError.value = errorMessage(e) }
}
const createSite = () => submit(
  () => unwrap(api.POST('/projects/{projectId}/sites', { ...path(), body: { name: siteForm.value.name, runtime: siteForm.value.runtime, gitUrl: siteForm.value.gitUrl || undefined, branch: siteForm.value.branch || undefined } })),
  () => { siteForm.value.name = ''; return sites.reload() },
)
const createDomain = () => submit(
  () => unwrap(api.POST('/projects/{projectId}/domains', { ...path(), body: domainForm.value })),
  () => { domainForm.value.hostname = ''; return domains.reload() },
)

const verifyDomain = (id: string) => submit(
  () => unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: id } } })),
  () => domains.reload(),
)

// Snapshot job + confirmable actions
const snapshotJob = ref('')
async function takeSnapshot() {
  await submit(async () => { snapshotJob.value = (await unwrap(api.POST('/projects/{projectId}/snapshots', { ...path(), body: {} }))).id }, () => {})
}
function snapshotDone() { push(t('workbench.project.snapshot_done')); snapshotJob.value = ''; void snapshots.reload(); void jobs.reload() }

type Pending = { title: string; request: ConfirmRequest; done: () => void }
const pending = ref<Pending>()
const restoreSnapshot = (id: string) => { pending.value = { title: t('workbench.project.restore_title'), request: (confirm) => api.POST('/snapshots/{snapshotId}/restore', { params: { path: { snapshotId: id } }, body: { confirm } }), done: () => { void snapshots.reload() } } }
const deleteDomain = (id: string) => { pending.value = { title: t('workbench.project.delete_domain_title'), request: (confirm) => api.DELETE('/domains/{domainId}', { params: { path: { domainId: id } }, body: { confirm } }), done: () => { void domains.reload() } } }
const deleteProject = () => { pending.value = { title: t('workbench.project.delete_title'), request: (confirm) => api.DELETE('/projects/{projectId}', { ...path(), body: { confirm } }), done: () => { void router.push('/workbench') } } }
function onPlanDone() { pending.value?.done(); push(t('common.done')) }
</script>

<template>
  <p v-if="loading" role="status">{{ t('common.loading') }}</p>
  <p v-else-if="error" role="alert" class="error">{{ error }}</p>
  <template v-else-if="project">
    <div class="row between">
      <h1>{{ project.name }} <Badge>{{ project.status }}</Badge></h1>
      <RouterLink to="/workbench">{{ t('workbench.project.back') }}</RouterLink>
    </div>

    <section class="stack" aria-labelledby="h-sites">
      <h2 id="h-sites">{{ t('workbench.project.sites') }}</h2>
      <EmptyState v-if="sites.data.value && !sites.data.value.length" :title="t('workbench.project.no_sites')" />
      <ul class="list">
        <li v-for="s in sites.data.value" :key="s.id" class="row between">
          <span><RouterLink :to="`/workbench/sites/${s.id}`">{{ s.name }}</RouterLink> <span class="muted mono">{{ s.runtime }}</span></span>
          <Badge :tone="siteTone[s.status]">{{ t(`site.status.${s.status}`) }}</Badge>
        </li>
      </ul>
    </section>

    <section class="stack" aria-labelledby="h-snap">
      <div class="row between">
        <h2 id="h-snap">{{ t('workbench.project.snapshots') }}</h2>
        <Button :disabled="!!snapshotJob" @click="takeSnapshot">{{ t('workbench.project.snapshot_create') }}</Button>
      </div>
      <JobProgress v-if="snapshotJob" :job-id="snapshotJob" @done="snapshotDone" />
      <ul class="list">
        <li v-for="s in snapshots.data.value" :key="s.id" class="row between">
          <span>{{ s.label }} <Badge>{{ s.kind }}</Badge> <span class="muted">{{ d(new Date(s.createdAt), 'long') }}</span></span>
          <Button @click="restoreSnapshot(s.id)">{{ t('workbench.project.restore') }}</Button>
        </li>
      </ul>
    </section>

    <section class="stack" aria-labelledby="h-dom">
      <h2 id="h-dom">{{ t('workbench.project.domains') }}</h2>
      <ul class="list">
        <li v-for="dom in domains.data.value" :key="dom.id" class="row between">
          <span>{{ dom.hostname }} <Badge :tone="certTone[dom.certificate]">{{ t(`domain.certificate.${dom.certificate}`) }}</Badge> <Badge :tone="verifyTone[dom.verification.status]">{{ t(`domain.verification.${dom.verification.status}`) }}</Badge></span>
          <span class="row">
            <Button v-if="dom.verification.status !== 'verified'" @click="verifyDomain(dom.id)">{{ t('workbench.project.verify_domain') }}</Button>
            <Button variant="ghost" @click="deleteDomain(dom.id)">{{ t('common.delete') }}</Button>
          </span>
        </li>
        <li v-for="dom in domains.data.value?.filter((x) => x.verification.status !== 'verified')" :key="`${dom.id}-dns`" class="muted mono">
          {{ `${dom.verification.txtName} TXT ${dom.verification.txtValue}` }} · {{ `${dom.hostname} ${dom.dnsTarget.type} ${dom.dnsTarget.value}` }}
        </li>
      </ul>
      <form v-if="sites.data.value?.length" class="row" @submit.prevent="createDomain">
        <Field v-slot="{ id }" class="grow" :label="t('workbench.project.hostname')"><input :id="id" v-model.trim="domainForm.hostname" required /></Field>
        <Field v-slot="{ id }" class="grow" :label="t('workbench.project.site')">
          <select :id="id" v-model="domainForm.siteId" required>
            <option value="" disabled>{{ t('common.choose') }}</option>
            <option v-for="s in sites.data.value" :key="s.id" :value="s.id">{{ s.name }}</option>
          </select>
        </Field>
        <Button type="submit">{{ t('workbench.project.domain_add') }}</Button>
      </form>
    </section>

    <section class="stack" aria-labelledby="h-jobs">
      <h2 id="h-jobs">{{ t('workbench.project.jobs') }}</h2>
      <ul class="list">
        <li v-for="j in jobs.data.value?.slice(0, 10)" :key="j.id" class="row between">
          <span class="mono">{{ j.type }}</span>
          <span class="row"><Badge :tone="jobTone[j.status]">{{ t(`job.status.${j.status}`) }}</Badge> <span class="muted">{{ d(new Date(j.createdAt), 'long') }}</span></span>
        </li>
      </ul>
    </section>

    <WebhookManager v-if="canManage" :project-id="projectId" editable />

    <p v-if="formError" class="error" role="alert">{{ formError }}</p>

    <Advanced>
      <div class="stack">
        <form class="card stack" @submit.prevent="createSite">
          <h2>{{ t('workbench.project.site_create') }}</h2>
          <Field v-slot="{ id }" :label="t('common.name')"><input :id="id" v-model.trim="siteForm.name" required /></Field>
          <Field v-slot="{ id }" :label="t('workbench.project.runtime')">
            <select :id="id" v-model="siteForm.runtime"><option v-for="r in ['static', 'php', 'php-legacy', 'compose']" :key="r" :value="r">{{ t(`runtime.${r}`) }}</option></select>
          </Field>
          <Field v-slot="{ id }" :label="t('workbench.project.git_url')"><input :id="id" v-model.trim="siteForm.gitUrl" inputmode="url" /></Field>
          <Field v-slot="{ id }" :label="t('workbench.project.branch')"><input :id="id" v-model.trim="siteForm.branch" /></Field>
          <div class="row"><Button variant="primary" type="submit">{{ t('workbench.project.site_create') }}</Button></div>
        </form>
        <dl class="card">
          <dt>{{ t('common.id') }}</dt><dd class="mono">{{ project.id }}</dd>
          <dt>{{ t('workbench.project.slug') }}</dt><dd class="mono">{{ project.slug }}</dd>
          <dt>{{ t('workbench.projects.isolation') }}</dt><dd>{{ t(`isolation.${project.isolation}`) }}</dd>
          <dt>{{ t('common.created') }}</dt><dd>{{ d(new Date(project.createdAt), 'long') }}</dd>
        </dl>
        <div class="card danger stack">
          <h2>{{ t('workbench.project.danger') }}</h2>
          <div class="row"><Button variant="danger" @click="deleteProject">{{ t('workbench.project.delete') }}</Button></div>
        </div>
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
</style>
