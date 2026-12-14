<script setup lang="ts">
import { hasNoWorkload } from './workload'
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Trash2, ExternalLink, Hourglass, Globe, Clock, Info } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { invalidateSubscriptions } from '@/api/lists'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TemporaryAddressDialog from '@/components/domain/TemporaryAddressDialog.vue'
import DocumentRootField from './kinds/DocumentRootField.vue'
import ServicePhp from './ServicePhp.vue'
import ServiceWebSettings from './ServiceWebSettings.vue'
import ServiceResources from './ServiceResources.vue'
import { normalizeDocumentRoot } from './documentRoot'
import { isPhpWebsite, newerStackVersion, noWebsiteReason } from './serviceSections'
import { documentRootPath } from './webSettings'
import { serviceAddress, temporaryButton } from '@/utils/address'
import type { Service, S } from '@/api/types'

/**
 * Einstellungen: grouped like a hosting panel - Allgemein, PHP, Webserver, Domains & Adressen, Ressourcen, Cron. Every change that touches the
 * running site is a plan first, then a job (start directory, PHP, web server settings, maintenance); nothing that is not built is faked.
 */
/** `stackApp`: the template service of the stack this website belongs to (its Einstellungen tab shows the website; deleting means deleting the application) */
const props = defineProps<{ service: Service; stackApp?: Service | null }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const isDatabase = computed(() => props.service.kind === 'database')
const noWorkload = computed(() => hasNoWorkload(props.service))
const routed = computed(() => !isDatabase.value && !noWorkload.value)
const hasPhp = computed(() => isPhpWebsite(props.service) && can('php.read'))
// no web server: say why instead of leaving the document root and PHP out silently
const noWebsite = computed(() => noWebsiteReason(props.service))
const storeItem = useLoad(() => (noWebsite.value === 'script' ? unwrap(api.GET('/store/{storeItemId}', { params: { path: { storeItemId: props.service.catalog?.catalogId ?? '' } } })).catch(() => null) : Promise.resolve(null)))
const newStack = computed(() => newerStackVersion(props.service, storeItem.data.value))

// the maintenance flag lives with the web settings; the resources section shows and switches it
const web = useLoad(() => (routed.value ? unwrap(api.GET('/services/{serviceId}/web-settings', { params: { path: { serviceId: props.service.id } } })) : Promise.resolve(null)))
const maintenance = computed(() => web.data.value?.maintenance === true)
function changed() { void web.reload(); emit('changed') }

const web_ = reactive({ runtime: props.service.website?.runtime ?? 'static' })
const currentRoot = computed(() => { const r = normalizeDocumentRoot(props.service.website?.documentRoot); return r.ok ? r.value : '.' })
const root = ref(currentRoot.value)
const rootNew = computed(() => normalizeDocumentRoot(root.value))
const rootChanged = computed(() => rootNew.value.ok && rootNew.value.value !== currentRoot.value)
const rootPreview = computed(() => documentRootPath(rootNew.value.ok ? rootNew.value.value : currentRoot.value))
const canManage = computed(() => can('service.manage') && props.service.status === 'online')
// the default page for an empty site is served by the control plane in development only; at the edge visitors see it in production
const emptyPreview = computed(() => (import.meta.env.DEV ? `/__default-pages/empty-site?lang=${locale.value.slice(0, 2)}` : ''))

/** The start directory changes in the cell without a new deployment: plan, confirm, job (`PUT /services/{id}/document-root`). */
function applyRoot() {
  const r = rootNew.value
  if (!r.ok) return
  confirmPlan({
    title: t('services.document_root.apply_title'),
    request: (confirm) => api.PUT('/services/{serviceId}/document-root', { params: { path: { serviceId: props.service.id } }, body: { documentRoot: r.value, confirm } }),
    onDone: () => { push(t('services.document_root.applied')); emit('changed') },
  })
}
const src = props.service.app?.source
const app = reactive({
  branch: src?.type === 'git' ? src.branch : '', tag: src?.type === 'image' ? src.tag : '',
  port: String(props.service.app?.port ?? ''), health: props.service.app?.healthCheck?.path ?? '/', build: props.service.app?.build ?? 'auto',
})
const busy = ref(false)
const error = ref('')

async function save() {
  busy.value = true
  error.value = ''
  try {
    const s = props.service
    const body = s.website
      ? { website: { ...s.website, runtime: web_.runtime } }
      : s.app
        ? s.app.runtime === 'binary'
          ? { app: { ...s.app, port: Number(app.port), healthCheck: { expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60, ...s.app.healthCheck, path: app.health } } } // a prebuilt program has no source and no build
          : { app: { ...s.app, port: Number(app.port), healthCheck: { expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60, ...s.app.healthCheck, path: app.health }, build: app.build, source: s.app.source?.type === 'git' ? { ...s.app.source, branch: app.branch } : s.app.source?.type === 'image' ? { ...s.app.source, tag: app.tag } : s.app.source } as S['AppSpec'] }
        : {}
    await unwrap(api.PATCH('/services/{serviceId}', { params: { path: { serviceId: s.id } }, body }))
    push(t('services.settings_saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function remove(withMembers = false) {
  const target = props.stackApp ?? props.service
  confirmPlan({
    title: t('services.delete_title', { name: target.name }),
    request: (confirm) => api.DELETE('/services/{serviceId}', { params: { path: { serviceId: target.id } }, body: { confirm, ...(withMembers ? { deleteMembers: true } : {}) } }),
    onDone: () => { invalidateSubscriptions(); push(t('services.deleted')); void router.push('/services') },
  })
}

const address = computed(() => serviceAddress(props.service, can('node.manage')))
const tempButton = computed(() => temporaryButton(props.service, can('domain.manage')))
const issuing = ref(false)

const sections = computed(() => [
  { id: 'general', show: true },
  { id: 'php', show: hasPhp.value },
  { id: 'web', show: routed.value && !simple.value },
  { id: 'domains', show: routed.value },
  { id: 'resources', show: !noWorkload.value },
  { id: 'cron', show: !isDatabase.value && can('cron.read') },
].filter((s) => s.show))
function jump(id: string) { document.getElementById(`set-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' }) }
</script>

<template>
  <div class="stack">
    <nav v-if="sections.length > 2" class="jump" :aria-label="t('svcset.nav')">
      <Button v-for="s in sections" :key="s.id" size="s" variant="ghost" @click="jump(s.id)">{{ t(`svcset.section.${s.id}`) }}</Button>
    </nav>

    <section id="set-general" class="stack">
      <Card :title="t('svcset.section.general')">
        <form class="form" @submit.prevent="save">
          <p class="small muted">{{ t('svcset.general_intro') }}</p>
          <div class="form-row">
            <TextField :model-value="service.name" disabled mono :label="t('svcset.name_label')" :hint="t('svcset.name_hint')" :help="t('svcset.name_help')" :example="t('svcset.name_example')" />
            <div class="soon">
              <TextField :model-value="''" disabled :label="t('svcset.description_label')" :hint="t('svcset.description_hint')" :help="t('svcset.description_help')" :example="t('svcset.description_example')" />
              <Badge tone="info">{{ t('web.soon') }}</Badge>
            </div>
          </div>
          <template v-if="service.website && !simple">
            <div class="form-row">
              <SelectField v-model="web_.runtime" :label="t('services.wizard.runtime')" :hint="t('services.wizard.runtime_hint')" :help="t('services.wizard.runtime_help')" :options="['static', 'php', 'php-legacy'].map((r) => ({ value: r, label: t(`runtime.${r}`) }))" />
              <div class="soon">
                <TextField :model-value="'/'" disabled mono :label="t('svcset.health_label')" :hint="t('svcset.health_website_hint')" :help="t('svcset.health_help')" :example="t('svcset.health_example')" />
                <Badge tone="info">{{ t('web.soon') }}</Badge>
              </div>
            </div>
          </template>
          <template v-else-if="service.app && !simple">
            <div v-if="service.app.runtime !== 'binary'" class="form-row">
              <TextField v-if="service.app.source?.type === 'git'" v-model="app.branch" :label="t('services.wizard.branch')" mono />
              <TextField v-else v-model="app.tag" :label="t('services.wizard.tag')" mono disabled />
              <SelectField v-model="app.build" :label="t('services.wizard.build')" :options="['auto', 'dockerfile', 'compose'].map((r) => ({ value: r, label: t(`services.wizard.build_${r}`) }))" />
            </div>
            <div class="form-row">
              <TextField v-model="app.port" type="number" :label="t('services.wizard.port')" />
              <TextField v-model="app.health" :label="t('svcset.health_label')" :hint="t('svcset.health_hint')" :help="t('svcset.health_help')" :example="t('svcset.health_example')" mono />
            </div>
          </template>
          <p v-if="error" class="err" role="alert">{{ error }}</p>
          <div v-if="(service.website || service.app) && !simple"><Button type="submit" variant="primary" :busy="busy">{{ t('common.save') }}</Button></div>
          <p v-if="(service.website || service.app) && !simple" class="small muted">{{ t('services.redeploy_note') }}</p>
        </form>
      </Card>

      <Card v-if="service.website" :title="t('services.document_root.title')">
        <form class="form" @submit.prevent="applyRoot">
          <p class="muted">{{ t('services.document_root.intro') }}</p>
          <DocumentRootField v-model="root" :environment-id="service.environmentId" :disabled="!canManage" />
          <p class="preview" aria-live="polite"><span class="small muted">{{ t('svcset.root_preview') }}</span> <code>{{ rootPreview }}</code></p>
          <p class="small muted">{{ t('svcset.root_empty') }}
            <a v-if="emptyPreview" :href="emptyPreview" target="_blank" rel="noopener noreferrer"><ExternalLink :size="12" aria-hidden="true" /> {{ t('defaultpages.nocontent_preview') }}</a>
          </p>
          <div><Button type="submit" variant="primary" :disabled="!canManage || !rootChanged">{{ t('services.document_root.apply') }}</Button></div>
          <p v-if="service.status !== 'online'" class="small muted">{{ t('services.document_root.needs_running') }}</p>
          <p class="small muted">{{ t('services.document_root.no_redeploy') }}</p>
        </form>
      </Card>

      <Card v-else-if="noWebsite" :title="t('services.document_root.title')">
        <p class="note" data-test="no-website"><Info :size="16" aria-hidden="true" /> {{ t(`svcset.nowebsite.${noWebsite}`) }}</p>
        <p v-if="newStack" class="note" data-test="stack-hint">
          <Info :size="16" aria-hidden="true" /> {{ t('svcset.nowebsite.stack_hint') }}
          <RouterLink :to="`/store/${service.catalog?.catalogId}`">{{ t('svcset.nowebsite.stack_link') }}</RouterLink>
        </p>
        <p class="small muted">{{ t('svcset.nowebsite.php_none') }}</p>
      </Card>
    </section>

    <section v-if="!hasPhp && service.kind === 'website' && service.runtime?.kind === 'static'" id="set-php-none" class="stack">
      <Card :title="t('svcset.section.php')">
        <p class="note" data-test="no-php"><Info :size="16" aria-hidden="true" /> {{ t('svcset.php_none_static') }}</p>
      </Card>
    </section>

    <section v-if="hasPhp" id="set-php" class="stack">
      <h2 class="sec">{{ t('svcset.section.php') }}</h2>
      <ServicePhp :service="service" @changed="changed" />
    </section>

    <section v-if="routed && !simple" id="set-web" class="stack">
      <Card :title="t('svcset.section.web')"><ServiceWebSettings :service="service" @changed="changed" /></Card>
    </section>

    <section v-if="routed" id="set-domains" class="stack">
      <Card :title="t('svcset.section.domains')">
        <div class="stack">
          <p class="muted">{{ t('svcset.domains_intro') }}</p>
          <p v-if="address.url"><span class="small muted">{{ t('services.address') }}</span> <a :href="address.url" target="_blank" rel="noopener noreferrer">{{ service.url }} <ExternalLink :size="12" aria-hidden="true" /></a>
            <Badge tone="info">{{ t(`svcset.url_kind.${address.kind}`) }}</Badge></p>
          <div class="row">
            <RouterLink :to="`/services/${service.id}/domains`" class="btn-link"><Globe :size="16" aria-hidden="true" /> {{ t('svcset.domains_manage') }}</RouterLink>
            <Button v-if="tempButton.visible" :variant="tempButton.prominent ? 'primary' : 'secondary'" :icon="Hourglass" @click="issuing = true">{{ t('temporary.button') }}</Button>
          </div>
          <p class="small muted">{{ t('svcset.domains_temp_hint') }}</p>
        </div>
      </Card>
    </section>

    <section v-if="!noWorkload" id="set-resources" class="stack">
      <Card :title="t('svcset.section.resources')"><ServiceResources :service="service" :maintenance="maintenance" @changed="changed" /></Card>
    </section>

    <section v-if="!isDatabase && can('cron.read')" id="set-cron" class="stack">
      <Card :title="t('svcset.section.cron')">
        <p class="muted">{{ t('svcset.cron_intro') }}</p>
        <RouterLink :to="`/environments/${service.environmentId}/cron`" class="btn-link"><Clock :size="16" aria-hidden="true" /> {{ t('svcset.cron_open') }}</RouterLink>
      </Card>
    </section>

    <Card v-if="can('service.manage')" :title="t('subscriptions.danger')" tone="danger">
      <template v-if="stackApp">
        <p class="muted">{{ t('services.stack.delete_hint', { name: stackApp.name }) }}</p>
        <div class="row">
          <Button variant="danger" :icon="Trash2" @click="remove(true)">{{ t('services.stack.delete_all') }}</Button>
          <Button :icon="Trash2" @click="remove(false)">{{ t('services.stack.delete_app_only') }}</Button>
        </div>
      </template>
      <template v-else>
        <p class="muted">{{ simple ? t('services.delete_hint.simple') : t('services.delete_hint') }}</p>
        <Button variant="danger" :icon="Trash2" @click="remove()">{{ t('services.delete') }}</Button>
      </template>
    </Card>

    <TemporaryAddressDialog v-if="issuing" :service-id="service.id" :project-id="service.projectId" :simple="simple" @close="issuing = false" @issued="emit('changed')" />
  </div>
</template>

<style scoped>
.jump { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.sec { font-size: var(--fs-l); margin: 0; }
.soon { display: grid; gap: var(--sp-2); align-content: start; }
.preview { margin: 0; }
.row { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.btn-link { display: inline-flex; gap: var(--sp-2); align-items: center; }
.err { color: var(--danger); margin: 0; }
.note { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0 0 var(--sp-2); }
section { scroll-margin-top: var(--sp-4); }
</style>
