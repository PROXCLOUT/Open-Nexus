<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Plus, Save, FlaskConical, Play, Zap, Webhook, Clock, Trash2, Workflow, List } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { useDialogs } from '@/composables/useDialogs'
import { useTabQuery } from '@/composables/useTabQuery'
import { useToasts } from '@/composables/useToasts'
import { allSubscriptions } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import Card from '@/components/ui/Card.vue'
import Tabs from '@/components/ui/Tabs.vue'
import Button from '@/components/ui/Button.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import Dialog from '@/components/ui/Dialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StepEditor from './StepEditor.vue'
import TriggerForm from './TriggerForm.vue'
import AutomationCanvas from './AutomationCanvas.vue'
import RunsPanel from './RunsPanel.vue'
import { STEP_TYPES, moveItem, newStep, newTrigger, nextStepId, type StepType } from './steps'
import type { AutomationDefinition, Job, Plan, S } from '@/api/types'

const props = defineProps<{ id?: string; runId?: string }>()
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { can } = useAuth()
const { showSecrets } = useDialogs()
const { push } = useToasts()

const isNew = computed(() => !props.id)
const loading = ref(!isNew.value)
const loadError = ref('')
const version = ref(0)
const saved = ref<S['Automation']>()
const draft = reactive<AutomationDefinition>({ name: '', description: '', enabled: true, trigger: newTrigger('event'), steps: [] })
const subscriptionId = ref('')
const scopes = ref<Option[]>([])
const saving = ref(false)
const error = ref('')
const dirty = ref(false)

const editable = computed(() => (isNew.value ? can('automation.manage') : !!saved.value?.permissions.includes('automation.manage')))
useCrumbTitle(computed(() => draft.name || undefined))

const allowed = computed(() => (isNew.value ? ['editor'] : ['editor', 'runs']))
const tab = useTabQuery(allowed)
const activeTab = computed(() => (props.runId ? 'runs' : tab.value))
const tabs = computed(() => allowed.value.map((x) => ({ id: x, label: t(`automations.tab.${x}`) })))

async function load() {
  if (!props.id) return
  loading.value = true
  try {
    const a = await unwrap(api.GET('/automations/{automationId}', { params: { path: { automationId: props.id } } }))
    saved.value = a
    version.value = a.version
    Object.assign(draft, { name: a.name, description: a.description ?? '', enabled: a.enabled, trigger: JSON.parse(JSON.stringify(a.trigger)), steps: JSON.parse(JSON.stringify(a.steps)) })
    subscriptionId.value = a.subscriptionId ?? ''
    await nextTick()
    dirty.value = false
  } catch (e) { loadError.value = errorMessage(e) } finally { loading.value = false }
}
onMounted(async () => {
  if (isNew.value) {
    const subs = await allSubscriptions().catch(() => [])
    scopes.value = [...(can('automation.platform') ? [{ value: '', label: t('automations.scope_platform') }] : []), ...subs.map((s) => ({ value: s.id, label: s.name }))]
    subscriptionId.value = String(route.query.subscription ?? scopes.value[0]?.value ?? '')
    const tpl = history.state?.template as AutomationDefinition | undefined
    if (tpl) Object.assign(draft, JSON.parse(JSON.stringify(tpl)))
  }
  await load()
})

watch(draft, () => { dirty.value = true }, { deep: true })
function touch<T>(fn: () => T): T { return fn() }
const addType = ref<StepType>('notify')
const addStep = () => touch(() => draft.steps.push(newStep(addType.value, nextStepId(draft.steps))))
// Canvas: view toggle (the list is the text alternative), selection, insert on an edge, delete with confirmation.
const view = ref<'canvas' | 'list'>('canvas')
const selected = ref<string>()
const selectedIndex = computed(() => draft.steps.findIndex((s) => s.id === selected.value))
function insertStep(after: number, type: StepType) {
  const step = newStep(type, nextStepId(draft.steps))
  draft.steps.splice(after + 1, 0, step)
  selected.value = step.id
}
const dropping = ref<string>()
async function dropStep() {
  const i = draft.steps.findIndex((s) => s.id === dropping.value)
  if (i >= 0) draft.steps.splice(i, 1)
  selected.value = undefined
}
const move = (i: number, to: number) => touch(() => { draft.steps = moveItem(draft.steps, i, to) })
const removeStep = (i: number) => touch(() => draft.steps.splice(i, 1))

async function save() {
  saving.value = true
  error.value = ''
  try {
    const def: AutomationDefinition = JSON.parse(JSON.stringify(draft))
    if (isNew.value) {
      const created = await unwrap(api.POST('/automations', { body: { ...def, subscriptionId: subscriptionId.value || null } }))
      if (created.webhookSecret) showSecrets({ title: t('automations.webhook_secret'), secrets: { [t('automations.webhook_secret')]: created.webhookSecret }, text: t('automations.webhook_secret_once') })
      push(t('automations.created'))
      dirty.value = false
      await router.replace(`/automations/${created.id}`)
    } else {
      await unwrap(api.PUT('/automations/{automationId}', { params: { path: { automationId: props.id as string }, header: { 'If-Match': String(version.value) } }, body: def }))
      push(t('automations.saved'))
      await load()
    }
  } catch (e) { error.value = errorMessage(e) } finally { saving.value = false }
}

// Test run -> plan (dry run, nothing is executed)
const testPlan = ref<Plan>()
const testing = ref(false)
async function test() {
  testing.value = true
  error.value = ''
  try { testPlan.value = (await unwrap(api.POST('/automations/{automationId}/test', { params: { path: { automationId: props.id as string } }, body: {} }))) as Plan } catch (e) { error.value = errorMessage(e) } finally { testing.value = false }
}
async function runNow() {
  try {
    const job = (await unwrap(api.POST('/automations/{automationId}/run', { params: { path: { automationId: props.id as string } }, body: {} }))) as Job
    push(t('automations.run_started_toast'), 'info')
    void job
    tab.value = 'runs'
  } catch (e) { push(errorMessage(e), 'danger') }
}

async function rotate() {
  try {
    const res = (await unwrap(api.POST('/automations/{automationId}/webhook/rotate-secret', { params: { path: { automationId: props.id as string } } }))) as Record<string, unknown>
    const secrets = Object.fromEntries(Object.entries(res).filter(([, v]) => typeof v === 'string')) as Record<string, string>
    showSecrets({ title: t('automations.webhook_secret'), secrets, text: t('automations.webhook_secret_once') })
  } catch (e) { push(errorMessage(e), 'danger') }
}
const removing = ref(false)
const remove = async () => {
  await unwrap(api.DELETE('/automations/{automationId}', { params: { path: { automationId: props.id as string } } }))
  push(t('automations.deleted'))
  await router.push('/automations')
}
const triggerIcon = computed(() => ({ event: Zap, webhook: Webhook, schedule: Clock })[draft.trigger.type])
const stepIds = (i: number) => draft.steps.filter((_, j) => j !== i).map((s) => s.id)
</script>

<template>
  <LoadState :loading="loading" :error="loadError" :ready="isNew || !!saved" :lines="6" @retry="load">
    <PageHeader :title="draft.name || t('automations.new')" :subtitle="saved ? t('automations.version', { version }) : undefined">
      <template v-if="editable">
        <Button v-if="!isNew" :icon="FlaskConical" :busy="testing" @click="test">{{ t('automations.test') }}</Button>
        <Button v-if="!isNew" :icon="Play" :disabled="dirty" @click="runNow">{{ t('automations.run_now') }}</Button>
        <Button variant="primary" :icon="Save" :busy="saving" :disabled="!draft.name || !draft.steps.length" @click="save">{{ t('common.save') }}</Button>
      </template>
    </PageHeader>
    <Tabs v-if="!isNew" :model-value="activeTab" :items="tabs" :label="t('nav.automations')" @update:model-value="tab = $event" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>

    <div v-if="activeTab === 'editor'" class="stack">
      <Card :title="t('automations.general')">
        <div class="form">
          <div class="form-row">
            <TextField v-model="draft.name" :label="t('automations.name')" :hint="t('automations.name_hint')" :example="t('automations.name_example')" required :disabled="!editable" @update:model-value="dirty = true" />
            <SelectField v-if="isNew" v-model="subscriptionId" :label="t('automations.scope')" :options="scopes" :hint="t('automations.scope_hint')" />
          </div>
          <TextField :model-value="draft.description ?? ''" :label="t('automations.description')" :hint="t('automations.description_hint')" :disabled="!editable" @update:model-value="draft.description = $event; dirty = true" />
          <Switch v-model="draft.enabled" :label="t('automations.enabled')" :hint="t('automations.enabled_hint')" :disabled="!editable" @update:model-value="dirty = true" />
        </div>
      </Card>

      <StepIntro :what="t('automations.intro_what')" :next="t('automations.intro_next')" />
      <div class="row between">
        <h2>{{ t('automations.steps') }}</h2>
        <div class="seg" role="group" :aria-label="t('automations.canvas.view')">
          <button type="button" :aria-pressed="view === 'canvas'" @click="view = 'canvas'"><Workflow :size="14" aria-hidden="true" /> {{ t('automations.canvas.view_canvas') }}</button>
          <button type="button" :aria-pressed="view === 'list'" @click="view = 'list'"><List :size="14" aria-hidden="true" /> {{ t('automations.canvas.view_list') }}</button>
        </div>
      </div>

      <div v-if="view === 'canvas'" class="canvas-layout">
        <AutomationCanvas :definition="draft" :selected="selected" :readonly="!editable" @select="selected = $event" @insert="insertStep" @remove="dropping = $event" />
        <aside class="panel" :aria-label="t('automations.canvas.panel')">
          <Card v-if="selected === 'trigger'" :title="t('automations.trigger')">
            <template #actions><component :is="triggerIcon" :size="18" aria-hidden="true" /></template>
            <TriggerForm :draft="draft" :is-new="isNew" :editable="editable" @dirty="dirty = true" @rotate="rotate" />
          </Card>
          <StepEditor v-else-if="selectedIndex >= 0" :key="selected" :step="draft.steps[selectedIndex]" :index="selectedIndex" :total="draft.steps.length" :others="stepIds(selectedIndex)" :readonly="!editable" panel @remove="dropping = selected" />
          <p v-else class="muted">{{ t('automations.canvas.panel_empty') }}</p>
        </aside>
      </div>

      <template v-else>
        <Card :title="t('automations.trigger')">
          <template #actions><component :is="triggerIcon" :size="18" aria-hidden="true" /></template>
          <TriggerForm :draft="draft" :is-new="isNew" :editable="editable" @dirty="dirty = true" @rotate="rotate" />
        </Card>
        <section :aria-label="t('automations.steps')" class="stack">
          <ol v-if="draft.steps.length" class="plain flow">
            <StepEditor v-for="(s, i) in draft.steps" :key="s.id" :step="s" :index="i" :total="draft.steps.length" :others="stepIds(i)" :readonly="!editable" @up="move(i, i - 1)" @down="move(i, i + 1)" @remove="removeStep(i)" />
          </ol>
          <p v-else class="muted">{{ t('automations.no_steps') }}</p>
          <div v-if="editable" class="row add">
            <SelectField v-model="addType" :label="t('automations.add_step')" :options="STEP_TYPES.map((x) => ({ value: x, label: t(`automations.step.${x}`) }))" />
            <Button :icon="Plus" @click="addStep">{{ t('automations.add_step') }}</Button>
          </div>
        </section>
      </template>
      <p class="small muted">{{ t('automations.approval_rule') }}</p>

      <Card v-if="!isNew && editable" :title="t('subscriptions.danger')" tone="danger">
        <Button variant="danger" :icon="Trash2" @click="removing = true">{{ t('automations.delete') }}</Button>
      </Card>
    </div>

    <RunsPanel v-else-if="id" :automation-id="id" :run-id="runId" />
  </LoadState>

  <Dialog v-if="testPlan" :title="t('automations.test_result')" @close="testPlan = undefined">
    <p class="muted">{{ t('automations.test_hint') }}</p>
    <PlanSteps :plan="testPlan" />
    <template #footer><Button variant="primary" @click="testPlan = undefined">{{ t('common.close') }}</Button></template>
  </Dialog>
  <ConfirmDialog v-if="dropping" :title="t('automations.remove_step')" :text="t('automations.remove_step_text', { id: dropping })" :confirm-label="t('common.delete')" danger :action="dropStep" @close="dropping = undefined" />
  <ConfirmDialog v-if="removing" :title="t('automations.delete')" :text="t('automations.delete_text', { name: draft.name })" :confirm-label="t('common.delete')" danger :action="remove" @close="removing = false" />
</template>

<style scoped>
.canvas-layout { display: grid; gap: var(--sp-4); grid-template-columns: minmax(0, 1fr) 24rem; align-items: start; }
@media (max-width: 1099px) { .canvas-layout { grid-template-columns: minmax(0, 1fr); } }
.panel { min-width: 0; }
.seg { display: inline-flex; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; background: var(--surface); }
.seg button { display: inline-flex; align-items: center; gap: var(--sp-1); min-height: 2.25rem; padding: 0 var(--sp-3); border: 0; background: transparent; cursor: pointer; font-weight: 600; color: var(--text-2); }
.seg button[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); }
.flow { display: grid; gap: var(--sp-3); position: relative; }
.add { align-items: end; }
h2 { margin-top: var(--sp-2); }
</style>
