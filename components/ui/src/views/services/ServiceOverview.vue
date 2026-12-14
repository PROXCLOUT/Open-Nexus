<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, XCircle, HelpCircle, KeyRound, ExternalLink, Hourglass } from 'lucide-vue-next'
import { api, useLoad, unwrap } from '@/composables/useApi'
import { useDialogs, jobSecrets } from '@/composables/useDialogs'
import { useAuth } from '@/composables/useAuth'
import { usePolling } from '@/composables/usePolling'
import { formatDate, formatBytes } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import CopyField from '@/components/ui/CopyField.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import TemporaryAddressDialog from '@/components/domain/TemporaryAddressDialog.vue'
import { serviceAddress, temporaryButton } from '@/utils/address'
import DiagnosisCard from '@/components/domain/DiagnosisCard.vue'
import StoreUpdateCard from '@/components/store/StoreUpdateCard.vue'
import DatabaseAdminPanel from '@/components/domain/DatabaseAdminPanel.vue'
import DatabaseExternalAccess from '@/components/domain/DatabaseExternalAccess.vue'
import ServicePortsPanel from '@/components/domain/ServicePortsPanel.vue'
import type { Service } from '@/api/types'
import ServiceImageCard from './ServiceImageCard.vue'
import ServiceGitKeyCard from './ServiceGitKeyCard.vue'
import { gitSourceOf } from './gitSource'
import { isImageService } from './workload'

const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t, locale } = useI18n()
const { can, simple } = useAuth()
const { confirmPlan, showSecrets } = useDialogs()

const health = useLoad(() => unwrap(api.GET('/services/{serviceId}/health', { params: { path: { serviceId: props.service.id } } })))
usePolling(() => health.reload(), 20_000)

const sentence = computed(() => {
  const s = props.service
  const kind = t(`services.kind_${s.kind}`)
  if (s.status === 'online') return t('services.sentence.online', { name: s.name, kind })
  if (s.status === 'stopped') return t('services.sentence.stopped', { name: s.name })
  if (s.status === 'deploying' || s.status === 'provisioning') return t('services.sentence.working', { name: s.name })
  return t('services.sentence.error', { name: s.name })
})
// The preview page is served by the control plane in development only; in production the edge shows it to visitors.
const previewUrl = computed(() => (import.meta.env.DEV ? `/__default-pages/empty-site?lang=${locale.value.slice(0, 2)}` : ''))
const address = computed(() => serviceAddress(props.service, can('node.manage')))
const tempButton = computed(() => temporaryButton(props.service, can('domain.manage')))
const issuing = ref(false)

function rotate() {
  confirmPlan({
    title: t('services.db.rotate'),
    request: (confirm) => api.POST('/services/{serviceId}/database/rotate-password', { params: { path: { serviceId: props.service.id } }, body: { confirm } }),
    onDone: (job) => {
      const secrets = jobSecrets(job)
      if (secrets) showSecrets({ title: t('services.db.new_password'), secrets, text: t('services.db.password_once') })
      emit('changed')
    },
  })
}
</script>

<template>
  <div class="stack">
    <p v-if="simple" class="sentence">{{ sentence }}</p>
    <DiagnosisCard v-if="service.diagnosis && service.status === 'error'" :diagnosis="service.diagnosis" @done="emit('changed')" />
    <StoreUpdateCard v-if="service.storeUpdate" :service="service" @changed="emit('changed')" />
    <Card v-if="service.kind === 'website' && !service.currentDeploymentId" :title="t('defaultpages.nocontent_title')">
      <p class="muted">{{ t('defaultpages.nocontent') }}</p>
      <p v-if="previewUrl"><a :href="previewUrl" target="_blank" rel="noopener noreferrer"><ExternalLink :size="14" aria-hidden="true" /> {{ t('defaultpages.nocontent_preview') }}</a></p>
    </Card>
    <p v-if="service.app?.source?.type === 'upload' && !service.currentDeploymentId" class="banner">{{ t('upload.waiting') }} <RouterLink :to="{ query: { tab: 'deployments' } }">{{ t('upload.waiting_link') }}</RouterLink></p>
    <p v-if="service.pendingRedeploy" class="banner">{{ t('services.pending_redeploy') }}</p>

    <div class="cols-2">
      <Card :title="t('services.health')">
        <div class="row"><StatusBadge kind="service" :value="service.status" /><StatusBadge v-if="health.data.value" kind="health" :value="health.data.value.status" /></div>
        <ul v-if="health.data.value?.checks?.length" class="plain stack-s checks">
          <li v-for="c in health.data.value.checks" :key="c.name" class="chk">
            <CheckCircle2 v-if="c.ok" :size="16" class="ok" aria-hidden="true" /><XCircle v-else :size="16" class="bad" aria-hidden="true" />
            <span>{{ c.name }}</span><span v-if="c.detail && !simple" class="small muted">{{ c.detail }}</span>
          </li>
        </ul>
        <p v-else-if="!health.loading.value" class="muted small"><HelpCircle :size="14" aria-hidden="true" /> {{ t('services.no_checks') }}</p>
        <p v-if="health.data.value?.checkedAt" class="small faint">{{ t('services.checked_at', { date: formatDate(health.data.value.checkedAt) }) }}</p>
      </Card>

      <Card :title="t('services.details')">
        <dl class="kv">
          <dt>{{ t('services.kind') }}</dt><dd>{{ t(`services.kind_${service.kind}`) }}</dd>
          <template v-if="address.url || tempButton.visible">
            <dt>{{ t('services.address') }}</dt>
            <dd class="addr">
              <a v-if="address.url" :href="address.url" target="_blank" rel="noopener noreferrer">{{ service.url }} <ExternalLink :size="12" aria-hidden="true" /></a>
              <Button v-if="tempButton.visible" size="s" :variant="tempButton.prominent ? 'primary' : 'secondary'" :icon="Hourglass" @click="issuing = true">{{ t('temporary.button') }}</Button>
              <span v-if="address.internal" class="small faint">{{ t('services.address_internal') }}: <code>{{ address.internal.replace(/^https?:\/\//, '') }}</code></span>
            </dd>
          </template>
          <template v-if="service.website && !simple">
            <dt>{{ t('services.wizard.runtime') }}</dt><dd>{{ t(`runtime.${service.website.runtime}`) }}</dd>
            <dt>{{ t('services.wizard.document_root') }}</dt><dd><code>{{ service.website.documentRoot }}</code></dd>
          </template>
          <template v-if="service.app && !simple">
            <dt>{{ t('services.wizard.source') }}</dt>
            <dd>
              <code v-if="service.app.binary">{{ service.app.binary.url }}</code>
              <code v-else-if="service.app.source?.type === 'git'">{{ service.app.source.url }}@{{ service.app.source.branch }}</code>
              <span v-else-if="service.app.source?.type === 'upload'">{{ t('upload.source') }}</span>
              <code v-else-if="service.app.source?.type === 'image'">{{ service.app.source.image }}:{{ service.app.source.tag }}</code>
            </dd>
            <template v-if="service.app.binary"><dt>{{ t('services.wizard.binary_sha256') }}</dt><dd><code class="small">{{ service.app.binary.sha256 }}</code></dd></template>
            <dt>{{ t('services.wizard.port') }}</dt><dd>{{ service.app.port }}</dd>
          </template>
          <template v-if="service.catalog && !simple"><dt>{{ t('services.catalog_app') }}</dt><dd>{{ service.catalog.catalogId }} {{ service.catalog.version }}</dd></template>
          <template v-if="!simple">
            <dt>{{ t('services.project') }}</dt><dd><RouterLink :to="`/projects/${service.projectId}`">{{ t('services.project_link') }}</RouterLink></dd>
            <dt>{{ t('services.environment') }}</dt><dd><RouterLink :to="`/environments/${service.environmentId}`">{{ t('services.environment_link') }}</RouterLink></dd>
          </template>
          <dt>{{ t('common.created') }}</dt><dd>{{ formatDate(service.createdAt) }}</dd>
        </dl>
      </Card>
    </div>

    <ServiceImageCard v-if="isImageService(service)" :service="service" />
    <ServiceGitKeyCard v-if="can('service.read') && gitSourceOf(service)?.private" :service="service" @changed="emit('changed')" />

    <Card v-if="service.database" :title="t('services.db.connection')">
      <dl class="kv conn">
        <dt>{{ t('services.db.engine') }}</dt><dd>{{ t(`services.wizard.engine_${service.database.engine}`) }} {{ service.database.version }} <Badge v-if="service.database.sizeMB != null">{{ formatBytes(service.database.sizeMB * 1024 * 1024) }}</Badge></dd>
      </dl>
      <div class="form-row conn-fields">
        <CopyField :label="t('services.db.host')" :value="service.database.connection.host" />
        <CopyField :label="t('services.db.port')" :value="String(service.database.connection.port)" />
        <CopyField :label="t('services.db.database')" :value="service.database.connection.database" />
        <CopyField :label="t('services.db.username')" :value="service.database.connection.username" />
      </div>
      <p class="small muted"><KeyRound :size="14" aria-hidden="true" /> {{ t('services.db.password_hidden') }}
        <template v-if="service.database.passwordRotatedAt"> {{ t('services.db.rotated_at', { date: formatDate(service.database.passwordRotatedAt, 'short') }) }}</template></p>
      <Button v-if="can('service.manage')" :icon="KeyRound" @click="rotate">{{ t('services.db.rotate') }}</Button>
      <DatabaseExternalAccess :service-id="service.id" :disabled="service.status !== 'online'" @changed="emit('changed')" />
      <DatabaseAdminPanel v-if="can('database.admin')" :service-id="service.id" :engine="service.database.engine" :disabled="service.status !== 'online'" />
    </Card>
    <!-- public TCP/UDP ports (game servers): not for databases, they have the restricted external access above -->
    <Card v-if="!service.database && can('service.read')"><ServicePortsPanel :service-id="service.id" :disabled="service.status === 'deploying' || service.status === 'provisioning'" /></Card>
    <TemporaryAddressDialog v-if="issuing" :service-id="service.id" :project-id="service.projectId" :simple="simple" @close="issuing = false" @issued="emit('changed')" />
  </div>
</template>

<style scoped>
.addr { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.sentence { font-size: var(--fs-l); margin: 0; }
.banner { padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); margin: 0; }
.chk { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.checks { margin-top: var(--sp-3); }
.ok { color: var(--ok); } .bad { color: var(--danger); }
.conn-fields { margin: var(--sp-3) 0; }
</style>
