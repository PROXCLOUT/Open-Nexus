<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowLeft, ArrowRight, FileText, Newspaper, LayoutGrid, PartyPopper, TriangleAlert, Server, Rocket, Link2, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { usePolling } from '@/composables/usePolling'
import { allSubscriptions, invalidateSubscriptions } from '@/api/lists'
import { useRoute } from 'vue-router'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import WizardShell from './WizardShell.vue'
import ChoiceCard from './ChoiceCard.vue'
import StepIntro from './StepIntro.vue'
import SitePreview from './SitePreview.vue'
import ProgressMap, { type Stage } from './ProgressMap.vue'
import type { Job, S } from '@/api/types'

/** New website for customers: choose what, give it a name, wait calmly, learn what happens next. */
const { t, te } = useI18n()
const { me } = useAuth()
const route = useRoute()

type Kind = 'simple' | 'wordpress' | 'catalog'
const step = ref(1)
const kind = ref<Kind>('simple')
const name = ref('')
const subscriptionId = ref(String(route.query.subscription ?? ''))
const busy = ref(false)
const error = ref('')
const job = ref<Job>()
const createdId = ref('')

const subs = useLoad(() => allSubscriptions(true))
const subOptions = computed(() => (subs.data.value ?? []).filter((s) => s.status === 'active').map((s) => ({ value: s.id, label: s.name })))
const subId = computed(() => subscriptionId.value || subOptions.value[0]?.value || '')
const catalog = useLoad(async () => (await unwrap(api.GET('/catalog', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items)

const chosen = ref<S['CatalogItem']>()
const inputs = reactive<Record<string, string | number | boolean>>({})
function choose(item?: S['CatalogItem']) {
  chosen.value = item
  for (const k of Object.keys(inputs)) delete inputs[k]
  for (const f of item?.inputs ?? []) inputs[f.key] = f.default ?? (f.type === 'bool' ? false : '')
  if (item?.id === 'wordpress') { inputs.adminEmail = me.value?.email ?? ''; inputs.siteTitle = '' }
}
const labelOf = (f: S['CatalogInputField']) => (f.labelKey && te(f.labelKey) ? t(f.labelKey) : te(`catalog.${chosen.value?.id}.input.${f.key}`) ? t(`catalog.${chosen.value?.id}.input.${f.key}`) : f.key)
const fieldText = (f: S['CatalogInputField'], part: 'hint' | 'help' | 'example') => (te(`cust.new.f_${f.key}_${part}`) ? t(`cust.new.f_${f.key}_${part}`) : undefined)
const visibleInputs = computed(() => (chosen.value?.inputs ?? []).filter((f) => f.required || kind.value === 'wordpress' && f.key === 'siteTitle'))

const kinds: { id: Kind; icon: typeof FileText }[] = [{ id: 'simple', icon: FileText }, { id: 'wordpress', icon: Newspaper }, { id: 'catalog', icon: LayoutGrid }]
const steps = computed(() => [t('cust.new.step_choose'), t('cust.new.step_details'), t('cust.new.step_done')])

function next() {
  if (kind.value === 'wordpress') choose(catalog.data.value?.find((c) => c.id === 'wordpress'))
  else if (kind.value === 'simple') choose(undefined)
  else if (chosen.value?.id === 'wordpress') choose(undefined)
  step.value = 2
}
const valid = computed(() => {
  if (!subId.value || name.value.trim().length < 2) return false
  if (kind.value === 'simple') return true
  return !!chosen.value && chosen.value.inputs.every((f) => !f.required || (inputs[f.key] !== '' && inputs[f.key] !== undefined))
})

function body(): S['ServiceInput'] {
  const base = { name: name.value.trim() }
  if (kind.value === 'simple') return { ...base, kind: 'website', website: { runtime: 'static', documentRoot: '/' } }
  return { ...base, kind: 'catalog', catalog: { catalogId: chosen.value?.id ?? '', inputs: { ...inputs } } }
}

async function create() {
  busy.value = true
  error.value = ''
  try {
    const j = (await unwrap(api.POST('/subscriptions/{subscriptionId}/services', { params: { path: { subscriptionId: subId.value } }, body: body() }))) as Job
    job.value = j
    createdId.value = j.resource?.id ?? ''
    invalidateSubscriptions()
    step.value = 3
    poll.start()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

const poll = usePolling(async () => {
  if (!job.value || step.value !== 3) return
  job.value = await unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.value.id } } }))
  if (job.value.status === 'succeeded' || job.value.status === 'failed') poll.stop()
}, 1500)
const state = computed(() => job.value?.status ?? 'queued')
// "Was passiert jetzt?" follows the real job: queued = preparing, running = starting, succeeded = everything done.
const stages = computed<Stage[]>(() => {
  const rank = state.value === 'succeeded' ? 4 : state.value === 'running' ? 1 : 0
  const st = (i: number): Stage['state'] => (i < rank ? 'done' : i === rank ? 'now' : 'wait')
  return [
    { id: 'room', icon: Server, label: t('cust.new.tl_room'), hint: t('cust.new.tl_room_hint'), state: st(0) },
    { id: 'start', icon: Rocket, label: t('cust.new.tl_start'), hint: t('cust.new.tl_start_hint'), state: st(1) },
    { id: 'addr', icon: Link2, label: t('cust.new.tl_address'), hint: t('cust.new.tl_address_hint'), state: st(2) },
    { id: 'backup', icon: ShieldCheck, label: t('cust.new.tl_backup'), hint: t('cust.new.tl_backup_hint'), state: st(3) },
  ]
})
const kindIcon = computed(() => kinds.find((k) => k.id === kind.value)?.icon ?? FileText)
const subSlug = computed(() => (subs.data.value ?? []).find((x) => x.id === subId.value)?.slug)
</script>

<template>
  <PageHeader :title="t('cust.new.title')" :subtitle="t('cust.new.subtitle')" />
  <LoadState :loading="subs.loading.value" :error="subs.error.value" :ready="!!subs.data.value" @retry="subs.reload()">
    <WizardShell :steps="steps" :current="step" :title="step === 3 && state !== 'succeeded' && state !== 'failed' ? t('cust.new.h_working') : undefined">
      <!-- 1: what -->
      <template v-if="step === 1">
        <StepIntro :what="t('cust.new.intro1')" :after="t('cust.new.intro1_after')" />
        <div class="choices" role="radiogroup" :aria-label="t('cust.new.step_choose')">
          <ChoiceCard v-for="k in kinds" :key="k.id" v-model="kind" name="kind" :value="k.id" :icon="k.icon" :title="t(`cust.new.kind_${k.id}`)" :hint="t(`cust.new.kind_${k.id}_hint`)" />
        </div>
      </template>

      <!-- 2: details -->
      <form v-else-if="step === 2" id="nsw" class="form" @submit.prevent="create">
        <StepIntro :what="t(`cust.new.details_${kind}`)" :after="t('cust.new.intro2_after')" />
        <SelectField v-if="subOptions.length > 1" v-model="subscriptionId" :label="t('cust.new.where')" :help="t('cust.new.where_help')" :options="subOptions" required />
        <TextField v-model="name" :label="t('cust.new.name')" :hint="t('cust.new.name_hint')" :help="t('cust.new.name_help')" :example="t('cust.new.name_example')" required />
        <SitePreview :name="name" :icon="kindIcon" :kind="t(`cust.new.kind_${kind}`)" :parent="subSlug" />
        <template v-if="kind === 'catalog'">
          <div class="cat" role="radiogroup" :aria-label="t('cust.new.kind_catalog')">
            <button v-for="c in catalog.data.value?.filter((x) => x.id !== 'wordpress')" :key="c.id" type="button" class="app" :class="{ on: chosen?.id === c.id }" role="radio" :aria-checked="chosen?.id === c.id" @click="choose(c)">
              <strong>{{ c.name }}</strong>
              <span>{{ te(c.descriptionKey) ? t(c.descriptionKey) : '' }}</span>
            </button>
          </div>
        </template>
        <template v-for="f in visibleInputs" :key="f.key">
          <TextField :model-value="String(inputs[f.key] ?? '')" :hint="fieldText(f, 'hint')" :help="fieldText(f, 'help')" :example="fieldText(f, 'example')" :type="f.type === 'secret' ? 'password' : f.type === 'email' ? 'email' : 'text'" :label="labelOf(f)" :required="f.required" :autocomplete="f.type === 'secret' ? 'new-password' : undefined" @update:model-value="inputs[f.key] = $event" />
        </template>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
      </form>

      <!-- 3: waiting / done -->
      <div v-else class="done" aria-live="polite">
        <template v-if="state === 'failed'">
          <TriangleAlert :size="40" class="bad" aria-hidden="true" />
          <p>{{ t('cust.new.failed') }}</p>
        </template>
        <template v-else-if="state === 'succeeded'">
          <PartyPopper :size="40" class="good" aria-hidden="true" />
          <p class="big">{{ t('cust.new.ready', { name }) }}</p>
          <ProgressMap class="wide" :stages="stages" :label="t('cust.new.tl_label')" />
          <ul class="next">
            <li>{{ t('cust.new.next_1') }}</li>
            <li>{{ t('cust.new.next_2') }}</li>
            <li>{{ t('cust.new.next_3') }}</li>
          </ul>
        </template>
        <template v-else>
          <p class="big">{{ t('cust.new.working', { name }) }}</p>
          <p class="muted">{{ t('cust.new.working_hint') }}</p>
          <ProgressMap class="wide" :stages="stages" :label="t('cust.new.tl_label')" />
        </template>
      </div>

      <template #actions>
        <template v-if="step === 1">
          <span />
          <Button variant="primary" :icon="ArrowRight" @click="next">{{ t('common.next') }}</Button>
        </template>
        <template v-else-if="step === 2">
          <Button variant="ghost" :icon="ArrowLeft" @click="step = 1">{{ t('common.back') }}</Button>
          <Button type="submit" form="nsw" variant="primary" :busy="busy" :disabled="!valid">{{ t('cust.new.create') }}</Button>
        </template>
        <template v-else-if="state === 'succeeded'">
          <Button to="/">{{ t('cust.new.to_home') }}</Button>
          <Button variant="primary" :to="createdId ? `/services/${createdId}` : '/services'">{{ t('cust.new.to_site') }}</Button>
        </template>
        <template v-else-if="state === 'failed'">
          <Button to="/help">{{ t('cust.card.help') }}</Button>
          <Button variant="primary" @click="step = 2">{{ t('common.back') }}</Button>
        </template>
      </template>
    </WizardShell>
  </LoadState>
</template>

<style scoped>
.choices { display: grid; gap: var(--sp-3); }
.cat { display: grid; gap: var(--sp-2); grid-template-columns: repeat(auto-fill, minmax(min(100%, 13rem), 1fr)); }
.app { display: grid; gap: 0.15rem; text-align: left; min-height: var(--touch); padding: var(--sp-3) var(--sp-4); border: 2px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); cursor: pointer; font: inherit; }
.app span { color: var(--text-2); font-size: var(--fs-s); }
.app.on { border-color: var(--accent-fill); background: var(--accent-soft); }
.app:focus-visible { outline: 3px solid var(--focus); outline-offset: 2px; }
.done { display: grid; justify-items: center; text-align: center; gap: var(--sp-3); padding: var(--sp-4) 0; }
.big { font-size: var(--fs-l); font-weight: 600; margin: 0; }
.good { color: var(--ok); } .bad { color: var(--danger); }
.wide { width: 100%; text-align: left; }
.next { text-align: left; margin: 0; padding-left: 1.2rem; display: grid; gap: var(--sp-2); max-width: 28rem; }
</style>
