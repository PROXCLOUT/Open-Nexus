<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Plus, Plug, ArrowRight, Download, Upload, KeyRound } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'
import AuthFields from './AuthFields.vue'
import ServiceAccountsPanel from './ServiceAccountsPanel.vue'
import type { S } from '@/api/types'

/** Integrations: external systems attached without code (cards with the state of each connection) and service accounts that call OpenNexus. */
const { t } = useI18n()
const { can } = useAuth()
const router = useRouter()
const { push } = useToasts()
const manage = computed(() => can('integration.manage'))

const allowed = computed(() => ['integrations', ...(can('serviceaccount.read') ? ['accounts'] : [])])
const tab = useTabQuery(allowed)
const tabs = computed(() => allowed.value.map((x) => ({ id: x, label: t(`integrations.tab.${x}`) })))

const list = useLoad(async () => (await unwrap(api.GET('/system/integrations', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items)
const templates = useLoad(async () => (await unwrap(api.GET('/system/integrations/templates', { params: { query: query({ perPage: 50 }) } }))).items)

const creating = ref(false)
const busy = ref(false)
const error = ref('')
const form = reactive({ templateId: '', key: '', name: '', baseUrl: 'https://', healthPath: '', auth: { type: 'none' } as Record<string, unknown> })

function open() {
  Object.assign(form, { templateId: '', key: '', name: '', baseUrl: 'https://', healthPath: '', auth: { type: 'none' } })
  error.value = ''
  creating.value = true
}
function pickTemplate(id: string) {
  form.templateId = id
  const tpl = templates.data.value?.find((x) => x.id === id)
  if (!tpl) return
  const i = tpl.integration
  Object.assign(form, { key: i.key, name: i.name, baseUrl: i.baseUrl, healthPath: i.healthPath ?? '', auth: { ...i.auth } })
}
async function create() {
  busy.value = true
  error.value = ''
  try {
    const body = { key: form.key, name: form.name, baseUrl: form.baseUrl, healthPath: form.healthPath || null, auth: form.auth, enabled: false, ...(form.templateId ? { templateId: form.templateId, applyTemplate: true } : {}) } as S['IntegrationInput']
    const created = await unwrap(api.POST('/system/integrations', { body }))
    push(t('integrations.created'))
    void router.push(`/system/integrations/${created.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

const toggling = ref('')
async function toggle(i: S['Integration'], enabled: boolean) {
  toggling.value = i.id
  try {
    await unwrap(api.PATCH('/system/integrations/{integrationId}', { params: { path: { integrationId: i.id } }, body: { enabled } }))
    push(enabled ? t('integrations.switched_on') : t('integrations.switched_off'))
  } catch (e) { push(errorMessage(e), 'danger') } finally { toggling.value = ''; void list.reload() }
}
</script>

<template>
  <PageHeader :title="t('integrations.title')" :subtitle="t('integrations.subtitle')">
    <Button v-if="tab === 'integrations' && manage" variant="primary" :icon="Plus" @click="open">{{ t('integrations.new') }}</Button>
  </PageHeader>
  <Tabs v-model="tab" :items="tabs" :label="t('integrations.title')" />

  <div v-if="tab === 'integrations'" class="stack">
    <HowItWorks :label="t('integrations.how.title')" :steps="[Plug, KeyRound, Download, Upload].map((icon, n) => ({ id: String(n + 1), icon, label: t(`integrations.how.${n + 1}`) }))" />
    <LoadState :loading="list.loading.value" :error="list.error.value" :ready="!!list.data.value" @retry="list.reload()">
      <EmptyState v-if="!list.data.value?.length" :icon="Plug" :title="t('integrations.empty')" :text="t('integrations.empty_hint')">
        <Button v-if="manage" variant="primary" :icon="Plus" @click="open">{{ t('integrations.new') }}</Button>
      </EmptyState>
      <div v-else class="grid wide">
        <Card v-for="i in list.data.value" :key="i.id">
          <div class="stack-s">
            <div class="row between">
              <strong class="name">{{ i.name }}</strong>
              <StatusBadge kind="integration" :value="i.status.state" />
            </div>
            <span class="small muted mono">{{ i.baseUrl }}</span>
            <p v-if="i.description" class="small muted">{{ i.description }}</p>
            <p v-if="i.status.lastError" class="small err" role="status">{{ t(i.status.lastError.code ?? 'integration.unreachable', i.status.lastError.params ?? {}) }}</p>
            <div class="row">
              <Badge :icon="Download">{{ t('integrations.count.routes', { n: i.counts?.routes ?? 0 }) }}</Badge>
              <Badge :icon="Upload">{{ t('integrations.count.actions', { n: i.counts?.actions ?? 0 }) }}</Badge>
              <Badge v-if="i.secrets.some((s) => !s.set)" tone="warn" :icon="KeyRound">{{ t('integrations.secret_missing_badge') }}</Badge>
            </div>
            <span v-if="i.status.lastCheckAt" class="small faint">{{ t('integrations.last_check', { when: formatDate(i.status.lastCheckAt) }) }}</span>
            <div class="row between">
              <Switch v-if="manage" :model-value="i.enabled" :label="t('integrations.enabled')" :hint="t('integrations.enabled_hint')" :disabled="toggling === i.id" @update:model-value="toggle(i, $event)" />
              <Button size="s" variant="ghost" :icon="ArrowRight" @click="router.push(`/system/integrations/${i.id}`)">{{ t('integrations.open') }}</Button>
            </div>
          </div>
        </Card>
      </div>
    </LoadState>
  </div>
  <ServiceAccountsPanel v-else />

  <FormDialog v-if="creating" :title="t('integrations.new')" :busy="busy" :error="error" size="l" @close="creating = false" @submit="create">
    <SelectField :model-value="form.templateId" :label="t('integrations.template')" :hint="t('integrations.template_hint')" :help="t('integrations.template_help')" :options="[{ value: '', label: t('integrations.template_none') }, ...(templates.data.value ?? []).map((x) => ({ value: x.id, label: t(x.nameKey) }))]" @update:model-value="pickTemplate" />
    <p v-if="form.templateId" class="small muted">{{ t(`integration.template.${form.templateId}.description`) }}</p>
    <div class="form-row">
      <TextField v-model="form.name" :label="t('integrations.name')" :hint="t('integrations.name_hint')" :example="t('integrations.name_example')" required />
      <TextField v-model="form.key" :label="t('integrations.key')" :hint="t('integrations.key_hint')" :help="t('integrations.key_help')" :example="t('integrations.key_example')" mono required />
    </div>
    <TextField v-model="form.baseUrl" :label="t('integrations.base_url')" :hint="t('integrations.base_url_hint')" :help="t('integrations.base_url_help')" :example="t('integrations.base_url_example')" mono required />
    <TextField v-model="form.healthPath" :label="t('integrations.health_path')" :hint="t('integrations.health_path_hint')" :example="t('integrations.health_path_example')" mono />
    <AuthFields v-model="form.auth" />
  </FormDialog>
</template>

<style scoped>
.name { overflow-wrap: anywhere; }
</style>
