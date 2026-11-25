<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Trash2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { invalidateSubscriptions } from '@/api/lists'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import DocumentRootField from './kinds/DocumentRootField.vue'
import { normalizeDocumentRoot } from './documentRoot'
import type { Service } from '@/api/types'

const props = defineProps<{ service: Service }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const router = useRouter()
const { can, simple } = useAuth()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const web = reactive({ runtime: props.service.website?.runtime ?? 'static' })
const currentRoot = computed(() => { const r = normalizeDocumentRoot(props.service.website?.documentRoot); return r.ok ? r.value : '.' })
const root = ref(currentRoot.value)
const rootNew = computed(() => normalizeDocumentRoot(root.value))
const rootChanged = computed(() => rootNew.value.ok && rootNew.value.value !== currentRoot.value)
const canManage = computed(() => can('service.manage') && props.service.status === 'online')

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
      ? { website: { ...s.website, runtime: web.runtime } }
      : s.app
        ? { app: { ...s.app, port: Number(app.port), healthCheck: { expectedStatus: '2xx', timeoutSeconds: 5, observeSeconds: 60, ...s.app.healthCheck, path: app.health }, build: app.build, source: s.app.source.type === 'git' ? { ...s.app.source, branch: app.branch } : { ...s.app.source, tag: app.tag } } }
        : {}
    await unwrap(api.PATCH('/services/{serviceId}', { params: { path: { serviceId: s.id } }, body }))
    push(t('services.settings_saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function remove() {
  confirmPlan({
    title: t('services.delete_title', { name: props.service.name }),
    request: (confirm) => api.DELETE('/services/{serviceId}', { params: { path: { serviceId: props.service.id } }, body: { confirm } }),
    onDone: () => { invalidateSubscriptions(); push(t('services.deleted')); void router.push('/services') },
  })
}
</script>

<template>
  <div class="stack">
    <Card v-if="(service.website || service.app) && !simple" :title="t('services.configuration')">
      <form class="form" @submit.prevent="save">
        <template v-if="service.website">
          <div class="form-row">
            <SelectField v-model="web.runtime" :label="t('services.wizard.runtime')" :options="['static', 'php', 'php-legacy'].map((r) => ({ value: r, label: t(`runtime.${r}`) }))" />
          </div>
        </template>
        <template v-else-if="service.app">
          <div class="form-row">
            <TextField v-if="service.app.source.type === 'git'" v-model="app.branch" :label="t('services.wizard.branch')" mono />
            <TextField v-else v-model="app.tag" :label="t('services.wizard.tag')" mono />
            <SelectField v-model="app.build" :label="t('services.wizard.build')" :options="['auto', 'dockerfile', 'compose'].map((r) => ({ value: r, label: t(`services.wizard.build_${r}`) }))" />
          </div>
          <div class="form-row">
            <TextField v-model="app.port" type="number" :label="t('services.wizard.port')" />
            <TextField v-model="app.health" :label="t('services.wizard.health_path')" mono />
          </div>
        </template>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <div><Button type="submit" variant="primary" :busy="busy">{{ t('common.save') }}</Button></div>
        <p class="small muted">{{ t('services.redeploy_note') }}</p>
      </form>
    </Card>

    <Card v-if="service.website" :title="t('services.document_root.title')">
      <form class="form" @submit.prevent="applyRoot">
        <p class="muted">{{ t('services.document_root.intro') }}</p>
        <DocumentRootField v-model="root" :environment-id="service.environmentId" :disabled="!canManage" />
        <div><Button type="submit" variant="primary" :disabled="!canManage || !rootChanged">{{ t('services.document_root.apply') }}</Button></div>
        <p v-if="service.status !== 'online'" class="small muted">{{ t('services.document_root.needs_running') }}</p>
        <p class="small muted">{{ t('services.document_root.no_redeploy') }}</p>
      </form>
    </Card>

    <Card v-if="can('service.manage')" :title="t('subscriptions.danger')" tone="danger">
      <p class="muted">{{ simple ? t('services.delete_hint.simple') : t('services.delete_hint') }}</p>
      <Button variant="danger" :icon="Trash2" @click="remove">{{ t('services.delete') }}</Button>
    </Card>
  </div>
</template>
