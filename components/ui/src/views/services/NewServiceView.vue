<script setup lang="ts">
import { toSlug, SLUG_PATTERN } from '@/utils/slug'
import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Globe, GitBranch, PackageOpen, Upload, Database, LayoutGrid, ArrowLeft, ArrowRight } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { databaseFits } from '@/utils/stack'
import { invalidateSubscriptions } from '@/api/lists'
import EnvironmentPicker from '@/components/domain/EnvironmentPicker.vue'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import HelpLinks from '@/components/store/HelpLinks.vue'
import WebsiteFields from './kinds/WebsiteFields.vue'
import GitFields from './kinds/GitFields.vue'
import BinaryFields from './kinds/BinaryFields.vue'
import UploadFields from './kinds/UploadFields.vue'
import UploadDeploy from './UploadDeploy.vue'
import DatabaseFields from './kinds/DatabaseFields.vue'
import { normalizeDocumentRoot } from './documentRoot'
import { looksLikeCredentialUrl } from './gitSource'
import { binaryArgs, binaryValid } from './binaryForm'
import { archiveNameValid, parseEnvLines, uploadFormValid, UPLOAD_MAX_BYTES, type UploadForm } from './uploadForm'
import JobProgress from '@/components/ui/JobProgress.vue'
import type { Job, S } from '@/api/types'

type Kind = 'website' | 'git' | 'upload' | 'binary' | 'database' | 'catalog'
const { t, te } = useI18n()
const route = useRoute()
const { confirmPlan } = useDialogs()
const router = useRouter()

const step = ref(1)
const kind = ref<Kind>('website')
const subscriptionId = String(route.query.subscription ?? '')
const environmentId = ref(String(route.query.environment ?? ''))
const name = ref('')
const busy = ref(false)
const error = ref('')
const jobId = ref('')
const createdId = ref('')
const archive = ref<File | null>(null)
const uploadStage = ref(false)


const kinds: { id: Kind; icon: typeof Globe }[] = [
  { id: 'website', icon: Globe }, { id: 'git', icon: GitBranch }, { id: 'upload', icon: Upload }, { id: 'binary', icon: PackageOpen }, { id: 'database', icon: Database }, { id: 'catalog', icon: LayoutGrid },
]


const forms = reactive({
  web: { runtime: 'static' as S['WebsiteRuntime'], phpVersion: '8.3', documentRoot: '.', gitUrl: '', gitPrivate: false, gitBranch: 'main' },
  git: { url: '', private: false, branch: 'main', build: 'auto' as 'auto' | 'dockerfile' | 'compose', port: '8080', health: '/', runtime: 'container' as 'container' | 'node', nodeVersion: '22', installCommand: 'npm ci', buildCommand: 'npm run build', startCommand: 'npm start' },
  upload: { nodeVersion: '22', startCommand: '', port: '3000', health: '/', env: '' } as UploadForm,
  binary: { url: '', sha256: '', archive: 'none' as 'none' | 'tar.gz' | 'zip', entrypoint: '', args: '', tls: false, port: '8080', health: '/' },
  db: { engine: 'mariadb' as S['DatabaseEngine'], version: '11', databaseName: '' },
})

// Catalog
const catalogQ = ref('')
const catalogList = useLoad(async () => (await unwrap(api.GET('/store', { params: { query: query({ kind: 'template', perPage: 100, sort: 'name', q: catalogQ.value || undefined }) } }))).items)
const chosen = ref<S['StoreItem']>()
const inputs = reactive<Record<string, string | number | boolean>>({})
function choose(item: S['StoreItem']) {
  chosen.value = item
  for (const k of Object.keys(inputs)) delete inputs[k]
  for (const f of item.inputs) inputs[f.key] = f.default ?? (f.type === 'bool' ? false : '')
  if (!name.value) name.value = item.id
}
const labelOf = (f: S['CatalogInputField']) => (f.label ? f.label : f.labelKey && te(f.labelKey) ? t(f.labelKey) : te(`catalog.${chosen.value?.id}.input.${f.key}`) ? t(`catalog.${chosen.value?.id}.input.${f.key}`) : f.key)

// Stack (ADR-0018, addendum): the template creates a database and a website itself; the customer may reuse a fitting database of the environment instead
const visibleInputs = computed(() => (chosen.value?.inputs ?? []).filter((f) => !f.hidden))
const requirement = computed(() => chosen.value?.stack?.requires?.[0])
const databases = ref<S['Service'][]>([])
const reuseId = ref('')
watch([() => chosen.value?.id, environmentId], async () => {
  databases.value = []
  reuseId.value = ''
  const req = requirement.value
  if (!req || !environmentId.value) return
  const res = await unwrap(api.GET('/services', { params: { query: query({ environmentId: environmentId.value, kind: 'database', perPage: 100 }) } })).catch(() => null)
  databases.value = (res?.items ?? []).filter((s) => databaseFits(s, req))
})
const reuseOptions = computed(() => databases.value.map((d) => ({ value: d.id, label: d.name })))

// hidden inputs are preset by the operator: nothing is sent for them, the server uses the stored default
const sentInputs = () => Object.fromEntries(Object.entries(inputs).filter(([k]) => visibleInputs.value.some((f) => f.key === k)))

const slugValid = computed(() => SLUG_PATTERN.test(toSlug(name.value)))

function body(): S['ServiceInput'] {
  const base = { name: toSlug(name.value) }
  if (kind.value === 'website') return { ...base, kind: 'website', website: { runtime: forms.web.runtime, documentRoot: rootValue(), ...(forms.web.runtime !== 'static' ? { php: { version: forms.web.phpVersion as '8.1' | '8.2' | '8.3' | '8.4', workerMode: false, memoryLimit: '256M', uploadMaxFilesize: '64M', postMaxSize: '64M', maxExecutionTime: 30, maxInputVars: 1000 } } : {}), ...(forms.web.gitUrl ? { source: { type: 'git' as const, url: forms.web.gitUrl, branch: forms.web.gitBranch, private: forms.web.gitPrivate } } : {}) } }
  if (kind.value === 'git') return { ...base, kind: 'app', app: { runtime: forms.git.runtime, ...(forms.git.runtime === 'node' ? { node: { version: forms.git.nodeVersion as '18' | '20' | '22' | '24', packageManager: 'npm' as const, installCommand: forms.git.installCommand, buildCommand: forms.git.buildCommand || null, startCommand: forms.git.startCommand, requireLockfile: true, workingDirectory: '.', nodeEnv: 'production' as const } } : {}), source: { type: 'git', url: forms.git.url, branch: forms.git.branch, private: forms.git.private }, build: forms.git.build, dockerfilePath: 'Dockerfile', composeFile: 'docker-compose.yml', port: Number(forms.git.port), healthCheck: { path: forms.git.health, expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60 }, exclusiveVolume: false } }
  if (kind.value === 'upload') return { ...base, kind: 'app', app: { runtime: 'node' as const, source: { type: 'upload' as const }, node: { version: forms.upload.nodeVersion, packageManager: 'npm' as const, ...(forms.upload.startCommand.trim() ? { startCommand: forms.upload.startCommand.trim() } : {}), requireLockfile: false, workingDirectory: '.', nodeEnv: 'production' as const }, port: Number(forms.upload.port), healthCheck: { path: forms.upload.health || '/', expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60 }, exclusiveVolume: false } as S['AppSpec'] }
  if (kind.value === 'binary') return { ...base, kind: 'app', app: { runtime: 'binary' as const, binary: { url: forms.binary.url.trim(), sha256: forms.binary.sha256.trim().toLowerCase(), archive: forms.binary.archive, ...(forms.binary.entrypoint.trim() ? { entrypoint: forms.binary.entrypoint.trim() } : {}), args: binaryArgs(forms.binary.args), tls: forms.binary.tls }, port: Number(forms.binary.port), healthCheck: { path: forms.binary.health, expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60 }, exclusiveVolume: false } as S['AppSpec'] }
  if (kind.value === 'database') return { ...base, kind: 'database', database: { engine: forms.db.engine, version: forms.db.version, ...(forms.db.databaseName ? { databaseName: forms.db.databaseName } : {}) } }
  return { ...base, kind: 'catalog', catalog: { catalogId: chosen.value?.id ?? '', inputs: sentInputs(), ...(reuseId.value ? { stack: { reuseDatabaseId: reuseId.value } } : {}) } }
}

function rootValue(): string {
  const r = normalizeDocumentRoot(forms.web.documentRoot)
  return r.ok ? r.value : '.'
}

const configValid = computed(() => {
  if (!environmentId.value || name.value.trim().length < 2) return false
  if (looksLikeCredentialUrl(kind.value === 'git' ? forms.git.url : kind.value === 'website' ? forms.web.gitUrl : '')) return false
  if (kind.value === 'git') return !!forms.git.url && !!forms.git.port
  if (kind.value === 'binary') return binaryValid(forms.binary)
  if (kind.value === 'upload') return !!archive.value && archiveNameValid(archive.value.name) && archive.value.size <= UPLOAD_MAX_BYTES && uploadFormValid(forms.upload)
  if (kind.value === 'catalog') return !!chosen.value && visibleInputs.value.every((f) => !f.required || inputs[f.key] !== '')
  if (kind.value === 'website') return normalizeDocumentRoot(forms.web.documentRoot).ok
  return true
})

async function create() {
  if (kind.value === 'catalog' && chosen.value?.stack) { // one plan lists every service that is created; nothing happens before the confirmation
    confirmPlan({
      title: t('services.wizard.stack_plan', { name: chosen.value.name }),
      request: (confirm) => api.POST('/environments/{environmentId}/services', { params: { path: { environmentId: environmentId.value } }, body: { ...body(), confirm } as S['ServiceInput'] }),
      onDone: (job) => { invalidateSubscriptions(); void router.push(`/services/${job.resource?.id}`) },
    })
    return
  }
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/environments/{environmentId}/services', { params: { path: { environmentId: environmentId.value } }, body: body() }))) as Job
    jobId.value = job.id
    createdId.value = job.resource?.id ?? ''
    invalidateSubscriptions()
    step.value = 3
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
function done(job: Job) {
  // the service of an uploaded app waits for its first archive: it goes up (and is looked into) right here, before the deployment starts
  if (kind.value === 'upload' && createdId.value) { if (job.status === 'succeeded') uploadStage.value = true; return }
  // a private repository needs its deploy key at GitHub first: the first deployment may fail, the key card is on the service page (ADR-0031)
  const privateRepo = (kind.value === 'git' && forms.git.private) || (kind.value === 'website' && forms.web.gitPrivate)
  if (job.status === 'succeeded' || (privateRepo && createdId.value)) void router.push(`/services/${job.resource?.id ?? createdId.value}`)
}
</script>

<template>
  <PageHeader :title="t('services.new')" :subtitle="t('common.step', { current: step, total: 3 })" />
  <LoadState :loading="false" error="" :ready="true">
    <div class="stack wiz">
      <Card v-if="step === 1" :title="t('services.wizard.choose')">
        <div class="kinds" role="radiogroup" :aria-label="t('services.wizard.choose')">
          <label v-for="k in kinds" :key="k.id" class="kind" :class="{ on: kind === k.id }">
            <input v-model="kind" type="radio" name="kind" :value="k.id" class="sr-only" />
            <component :is="k.icon" :size="24" aria-hidden="true" />
            <strong>{{ t(`services.wizard.kind_${k.id}`) }}</strong>
            <span class="small muted">{{ t(`services.wizard.kind_${k.id}_hint`) }}</span>
          </label>
        </div>
        <div class="foot"><Button variant="primary" :icon="ArrowRight" @click="step = 2">{{ t('common.next') }}</Button></div>
      </Card>

      <Card v-else-if="step === 2" :title="t(`services.wizard.kind_${kind}`)">
        <form class="form" @submit.prevent="create">
          <div class="form-row">
            <EnvironmentPicker v-model="environmentId" only-active :subscription-id="subscriptionId || undefined" />
            <TextField v-model="name" :label="t('services.name')" :hint="slugValid ? t('services.name_slug', { slug: toSlug(name) }) : t('services.name_hint')" :example="t('services.name_example')" :error="name && !slugValid ? t('services.name_invalid') : ''" required />
          </div>

          <WebsiteFields v-if="kind === 'website'" :environment-id="environmentId" :form="forms.web" />
          <GitFields v-if="kind === 'git'" :environment-id="environmentId" :form="forms.git" />
          <UploadFields v-if="kind === 'upload'" v-model:file="archive" :form="forms.upload" />
          <BinaryFields v-if="kind === 'binary'" :form="forms.binary" />
          <DatabaseFields v-if="kind === 'database'" :form="forms.db" />

          <template v-if="kind === 'catalog'">
            <TextField v-model="catalogQ" :label="t('table.search')" @update:model-value="catalogList.reload()" />
            <LoadState :loading="catalogList.loading.value" :error="catalogList.error.value" :ready="!!catalogList.data.value">
              <div class="cat">
                <button v-for="c in catalogList.data.value" :key="c.id" type="button" class="card-item" :class="{ on: chosen?.id === c.id }" :aria-pressed="chosen?.id === c.id" @click="choose(c)">
                  <strong>{{ c.name }}</strong>
                  <span class="small muted">{{ t(`catalog.category.${c.category}`) }} · {{ c.version }}</span>
                  <span class="small">{{ te(c.descriptionKey) ? t(c.descriptionKey) : '' }}</span>
                </button>
              </div>
            </LoadState>
            <template v-if="chosen">
              <template v-if="chosen.stack">
                <p class="small muted">{{ t('services.wizard.stack_note') }}</p>
                <SelectField
                  v-if="requirement && reuseOptions.length" v-model="reuseId" :label="t('services.wizard.stack_reuse')" :empty="t('services.wizard.stack_reuse_new')" :options="reuseOptions"
                  :hint="t('services.wizard.stack_reuse_hint')" :help="t('services.wizard.stack_reuse_help')" :example="reuseOptions[0]?.label"
                />
              </template>
              <div v-for="f in visibleInputs" :key="f.key" class="one">
                <Switch v-if="f.type === 'bool'" :model-value="Boolean(inputs[f.key])" :label="labelOf(f)" :hint="f.hint ?? undefined" :help="f.help ?? undefined" :example="f.example ?? undefined" @update:model-value="inputs[f.key] = $event" />
                <SelectField v-else-if="f.type === 'select'" :model-value="String(inputs[f.key])" :label="labelOf(f)" :hint="f.hint ?? undefined" :help="f.help ?? undefined" :example="f.example ?? undefined" :options="(f.options ?? []).map((o) => ({ value: o, label: o }))" :required="f.required" @update:model-value="inputs[f.key] = $event" />
                <TextField v-else :model-value="String(inputs[f.key])" :type="f.type === 'secret' ? 'password' : f.type === 'int' ? 'number' : f.type === 'email' ? 'email' : 'text'" :label="labelOf(f)" :hint="f.hint ?? undefined" :help="f.help ?? undefined" :example="f.example ?? undefined" :required="f.required" :autocomplete="f.type === 'secret' ? 'new-password' : undefined" @update:model-value="inputs[f.key] = f.type === 'int' ? Number($event) : $event" />
              <HelpLinks :links="f.links" />
              </div>
            </template>
          </template>

          <p v-if="error" class="err" role="alert">{{ error }}</p>
          <div class="foot">
            <Button variant="ghost" :icon="ArrowLeft" @click="step = 1">{{ t('common.back') }}</Button>
            <Button type="submit" variant="primary" :busy="busy" :disabled="!configValid">{{ t('services.wizard.create') }}</Button>
          </div>
        </form>
      </Card>

      <Card v-else :title="t('services.wizard.creating')">
        <JobProgress :job-id="jobId" @done="done" />
        <UploadDeploy v-if="uploadStage" :service-id="createdId" :file="archive" :env="parseEnvLines(forms.upload.env).items" auto @deployed="(j) => router.push(`/services/${j.resource?.id ?? createdId}`)" />
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.wiz { max-width: 56rem; }
.one { display: grid; gap: var(--sp-2); }
.kinds { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 13rem), 1fr)); gap: var(--sp-3); }
.kind { display: grid; gap: var(--sp-1); align-content: start; padding: var(--sp-4); border: 1px solid var(--border-strong); border-radius: var(--radius-l); cursor: pointer; background: var(--surface); }
.kind:hover { border-color: var(--text-3); }
.kind.on, .kind:has(input:checked) { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
.kind:has(input:focus-visible) { outline: 2px solid var(--focus); outline-offset: 2px; }
.foot { display: flex; justify-content: space-between; gap: var(--sp-2); margin-top: var(--sp-4); }
.cat { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 14rem), 1fr)); gap: var(--sp-3); max-height: 22rem; overflow: auto; padding: 2px; }
.card-item { display: grid; gap: 0.2rem; text-align: left; padding: var(--sp-3); border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); cursor: pointer; align-content: start; }
.card-item.on { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
</style>
