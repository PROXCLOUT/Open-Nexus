<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Ban, CheckCircle2, Download, FileText, FlaskConical, History, Network, Rocket, Save, Terminal, Trash2, Undo2, Package, ListChecks, Tag, Layers } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { useDialogs } from '@/composables/useDialogs'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import StoreExportDialog from '@/components/store/StoreExportDialog.vue'
import Tabs, { type TabItem } from '@/components/ui/Tabs.vue'
import InputsBuilder from '@/components/store/InputsBuilder.vue'
import { clone, draftFrom, isDirty, patchBody, PHASES, type Draft } from '@/components/store/storeAdmin'
import GeneralTab from './GeneralTab.vue'
import SourceTab from './SourceTab.vue'
import ScriptsTab from './ScriptsTab.vue'
import RightsTab from './RightsTab.vue'
import PricingTab from './PricingTab.vue'
import StackTab from './StackTab.vue'
import ImageApprovalCard from './ImageApprovalCard.vue'
import VersionsTab from './VersionsTab.vue'
import TestRunTab from './TestRunTab.vue'
import type { S } from '@/api/types'

/**
 * Edit one Store entry (ADR-0018): general, source, inputs, scripts, rights and network, versions, test run. Saving writes the working
 * copy (a new version only when code-relevant fields changed after publishing); publish, disable, enable and delete go through plan and confirm.
 */
const props = defineProps<{ id: string }>()
const { t } = useI18n()
const { singleOwner } = useAuth()
const router = useRouter()
const { confirmPlan } = useDialogs()
const exporting = ref(false)
const { push } = useToasts()

const { data: loaded, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/store/items/{storeItemId}', { params: { path: { storeItemId: props.id } } })))
useCrumbTitle(computed(() => loaded.value?.name))

const detail = ref<S['StoreItemAdminDetail']>()
const draft = ref<Draft>()
const base = ref<Draft>()
const findings = ref<S['StoreScriptFinding'][]>([])
const reloadKey = ref(0)
const docKey = ref('0')
function adopt(d: S['StoreItemAdminDetail']) {
  detail.value = d
  base.value = draftFrom(d)
  draft.value = clone(base.value)
  findings.value = d.findings ?? []
  docKey.value = `${d.id}:${d.headVersion}:${Date.now()}`
}
watch(loaded, (d) => { if (d && !draft.value) adopt(d) }, { immediate: true })

// BC-04: an image template needs the approval on the servers (their own lists) before customers can install it
const isImageTemplate = computed(() => detail.value?.kind === 'template' && detail.value.head.source?.type === 'image')
// publishing is blocked until every server has approved the image (null: not known yet)
const approvalComplete = ref<boolean | null>(null)
// known on every tab, not only where the card is shown (the card keeps it fresh while it is open)
watch([isImageTemplate, () => props.id, reloadKey], async () => {
  if (!isImageTemplate.value) { approvalComplete.value = null; return }
  approvalComplete.value = await unwrap(api.GET('/system/store/items/{storeItemId}/image-approval', { params: { path: { storeItemId: props.id } } })).then((a) => a.complete, () => null)
}, { immediate: true })
const approvalMissing = computed(() => isImageTemplate.value && approvalComplete.value !== true)
const dirty = computed(() => !!draft.value && !!base.value && isDirty(draft.value, base.value))
const hasScripts = computed(() => !!draft.value && PHASES.some((p) => draft.value!.scripts[p].trim() !== ''))
const tabs = computed<TabItem[]>(() => [
  { id: 'general', label: t('storeadmin.tab.general'), icon: FileText },
  { id: 'source', label: t('storeadmin.tab.source'), icon: Package },
  { id: 'inputs', label: t('storeadmin.tab.inputs'), icon: ListChecks, badge: draft.value?.inputs.length || undefined },
  { id: 'scripts', label: t('storeadmin.tab.scripts'), icon: Terminal },
  ...(detail.value?.kind === 'template' ? [{ id: 'stack', label: t('storeadmin.tab.stack'), icon: Layers, badge: draft.value?.stack.enabled ? 1 : undefined }] : []),
  { id: 'rights', label: t('storeadmin.tab.rights'), icon: Network },
  ...(singleOwner.value ? [] : [{ id: 'pricing', label: t('storeadmin.tab.pricing'), icon: Tag }]), // Einzelbetrieb: no store prices
  { id: 'versions', label: t('storeadmin.tab.versions'), icon: History, badge: detail.value?.versions },
  { id: 'test', label: t('storeadmin.tab.test'), icon: FlaskConical },
])
const tab = useTabQuery(computed(() => tabs.value.map((x) => x.id)))

const saving = ref(false)
const saveError = ref('')
async function save() {
  if (!draft.value || !base.value || !dirty.value) return
  saving.value = true
  saveError.value = ''
  try {
    const d = await unwrap(api.PATCH('/system/store/items/{storeItemId}', { params: { path: { storeItemId: props.id } }, body: patchBody(draft.value, base.value) }))
    adopt(d)
    reloadKey.value++
    push(d.versionCreated ? t('storeadmin.saved_version', { version: d.headVersion }) : t('storeadmin.saved'))
  } catch (e) { saveError.value = errorMessage(e) } finally { saving.value = false }
}
const discard = () => { if (base.value) { draft.value = clone(base.value); docKey.value = `${props.id}:discard:${Date.now()}` } }

async function refresh() {
  const d = await unwrap(api.GET('/system/store/items/{storeItemId}', { params: { path: { storeItemId: props.id } } }))
  adopt(d)
  reloadKey.value++
}
type Action = 'publish' | 'disable' | 'enable'
function act(action: Action) {
  const d = detail.value
  if (!d) return
  const path = `/system/store/items/{storeItemId}/${action}` as const
  confirmPlan({
    title: t(`storeadmin.action.${action}`, { name: d.name }),
    request: (confirm) => api.POST(path, { params: { path: { storeItemId: d.id } }, body: { confirm } }),
    onDone: () => { push(t(`storeadmin.done.${action}`, { name: d.name })); void refresh() },
  })
}
function remove() {
  const d = detail.value
  if (!d) return
  confirmPlan({
    title: t('storeadmin.action.delete', { name: d.name }),
    request: (confirm) => api.DELETE('/system/store/items/{storeItemId}', { params: { path: { storeItemId: d.id } }, body: { confirm } }),
    onDone: () => { push(t('storeadmin.done.delete', { name: d.name })); void router.push('/system/store-items') },
  })
}

const tone = { draft: 'neutral', published: 'ok', disabled: 'warn' } as const
const canPublish = computed(() => !!detail.value && detail.value.status !== 'disabled' && !detail.value.head.sealed && !dirty.value && !approvalMissing.value)
const testVersion = computed(() => detail.value?.headVersion ?? '1.0.0')
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!detail && !!draft" :lines="6" @retry="reload">
    <template v-if="detail && draft && base">
      <PageHeader :title="detail.name" :subtitle="detail.id">
        <template #status>
          <Badge :tone="tone[detail.status]" dot>{{ t(`storeadmin.status.${detail.status}`) }}</Badge>
          <Badge>{{ t('storeadmin.working', { version: detail.headVersion }) }}</Badge>
          <Badge v-if="detail.publishedVersion" tone="info">{{ t('storeadmin.published_version', { version: detail.publishedVersion }) }}</Badge>
        </template>
        <span v-if="dirty && detail.status !== 'disabled' && !detail.head.sealed" class="small muted" data-test="save-first" role="status">{{ t('storeadmin.save_first_line') }}</span>
        <Button v-if="detail.status !== 'disabled'" variant="primary" :icon="Rocket":disabled="!canPublish" :title="dirty ? t('storeadmin.save_first') : approvalMissing ? t('storeadmin.approval.publish_blocked') : undefined" @click="act('publish')">{{ t('storeadmin.publish') }}</Button>
        <Button v-else variant="primary" :icon="CheckCircle2" @click="act('enable')">{{ t('storeadmin.enable') }}</Button>
        <template #more>
          <Button variant="ghost" :icon="Download" data-test="export-open" @click="exporting = true">{{ t('storeadmin.export.open') }}</Button>
          <Button v-if="detail.status === 'published'" variant="ghost" :icon="Ban" @click="act('disable')">{{ t('storeadmin.disable') }}</Button>
          <Button variant="ghost" :icon="Trash2" @click="remove">{{ t('storeadmin.delete') }}</Button>
        </template>
      </PageHeader>
      <StoreExportDialog v-if="exporting" :id="detail.id" :name="detail.name" :head-version="detail.headVersion" :published-version="detail.publishedVersion ?? null" @close="exporting = false" />

      <p v-if="detail.head.sealed" class="note" role="note">{{ t('storeadmin.sealed_note', { version: detail.headVersion }) }}</p>
      <p v-else-if="detail.publishedVersion" class="note" role="note">{{ t('storeadmin.working_note', { version: detail.headVersion, published: detail.publishedVersion }) }}</p>

      <Tabs v-model="tab" :items="tabs" :label="t('storeadmin.tabs')" />
      <GeneralTab v-if="tab === 'general'" v-model="draft" />
      <SourceTab v-else-if="tab === 'source'" v-model="draft" />
      <section v-else-if="tab === 'inputs'" class="stack">
        <p class="muted">{{ t('storeadmin.inputs.intro') }}</p>
        <InputsBuilder v-model="draft.inputs" />
      </section>
      <ScriptsTab v-else-if="tab === 'scripts'" v-model="draft" :findings="findings" :doc-key="docKey" @findings="findings = $event" />
      <StackTab v-else-if="tab === 'stack'" v-model="draft" />
      <RightsTab v-else-if="tab === 'rights'" v-model="draft" />
      <PricingTab v-else-if="tab === 'pricing'" v-model="draft" />
      <div v-else-if="tab === 'versions'" class="stack">
        <ImageApprovalCard v-if="isImageTemplate" :item-id="detail.id" :reload-key="reloadKey" @complete="approvalComplete = $event" />
        <VersionsTab :item-id="detail.id" :reload-key="reloadKey" :can-publish="canPublish" @publish="act('publish')" />
      </div>
      <TestRunTab v-else :item-id="detail.id" :version="testVersion" :inputs="detail.head.inputs" :dirty="dirty" :has-scripts="hasScripts" />

      <div v-if="tab !== 'versions' && tab !== 'test'" class="savebar" role="region" :aria-label="t('storeadmin.savebar')">
        <p class="small" :class="saveError ? 'err' : 'muted'" :role="saveError ? 'alert' : 'status'">{{ saveError || (dirty ? t('storeadmin.unsaved') : t('storeadmin.nothing_changed')) }}</p>
        <Button variant="ghost" :icon="Undo2" :disabled="!dirty" @click="discard">{{ t('storeadmin.discard') }}</Button>
        <Button variant="primary" :icon="Save" :busy="saving" :disabled="!dirty" @click="save">{{ t('common.save') }}</Button>
      </div>
    </template>
  </LoadState>
</template>

<style scoped>
.note { margin: 0 0 var(--sp-4); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--info); border-radius: var(--radius); background: color-mix(in srgb, var(--info) 8%, var(--surface)); }
.savebar { position: sticky; bottom: 0; display: flex; gap: var(--sp-3); align-items: center; justify-content: flex-end; flex-wrap: wrap; margin-top: var(--sp-5); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); box-shadow: var(--shadow-1); }
.savebar p { margin: 0 auto 0 0; }
</style>
