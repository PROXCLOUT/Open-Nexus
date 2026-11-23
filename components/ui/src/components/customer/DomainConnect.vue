<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowLeft, ArrowRight, CheckCircle2, Hourglass, Loader2, PartyPopper, Globe, PencilLine, Server, Lock, Rocket } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { allSubscriptions } from '@/api/lists'
import { usePolling } from '@/composables/usePolling'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import WizardShell from './WizardShell.vue'
import StepIntro from './StepIntro.vue'
import ProgressMap, { type Stage } from './ProgressMap.vue'
import type { Domain, Job } from '@/api/types'

/** Connect a domain in three calm steps: which address, what to enter at the provider (copy buttons), check with a friendly waiting state. */
const props = defineProps<{ existingId?: string }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const step = ref(1)
const hostname = ref('')
const subscriptionId = ref('')
const serviceId = ref('')
const subs = ref<Option[]>([])
const services = ref<Option[]>([])
const busy = ref(false)
const error = ref('')
const domain = ref<Domain>()
const job = ref<Job>()
const checked = ref(false)

onMounted(async () => {
  if (props.existingId) {
    try { domain.value = await unwrap(api.GET('/domains/{domainId}', { params: { path: { domainId: props.existingId } } })); step.value = 2 } catch (e) { error.value = errorMessage(e) }
    return
  }
  subs.value = (await allSubscriptions().catch(() => [])).map((s) => ({ value: s.id, label: s.name }))
  subscriptionId.value = subs.value[0]?.value ?? ''
  await loadServices()
})
async function loadServices() {
  services.value = []
  if (!subscriptionId.value) return
  try {
    const res = await unwrap(api.GET('/subscriptions/{subscriptionId}/services', { params: { path: { subscriptionId: subscriptionId.value }, query: query({ perPage: 100 }) } }))
    services.value = res.items.filter((s) => s.kind !== 'database').map((s) => ({ value: s.id, label: s.name }))
    serviceId.value = services.value[0]?.value ?? ''
  } catch { /* the target can be chosen later */ }
}

async function create() {
  busy.value = true
  error.value = ''
  try {
    domain.value = await unwrap(api.POST('/subscriptions/{subscriptionId}/domains', { params: { path: { subscriptionId: subscriptionId.value } }, body: { hostname: hostname.value.trim().toLowerCase(), serviceId: serviceId.value || null } }))
    step.value = 2
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

const verified = computed(() => domain.value?.verification.status === 'verified')
async function check() {
  if (!domain.value) return
  busy.value = true
  error.value = ''
  checked.value = false
  try {
    job.value = (await unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: domain.value.id } } }))) as Job
    step.value = 3
    poll.start()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const poll = usePolling(async () => {
  if (!job.value || step.value !== 3 || checked.value) return
  job.value = await unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.value.id } } }))
  if (job.value.status === 'succeeded' || job.value.status === 'failed') {
    if (domain.value) domain.value = await unwrap(api.GET('/domains/{domainId}', { params: { path: { domainId: domain.value.id } } }))
    checked.value = true
    emit('changed')
  }
}, 1500)
// Live status: the diagram follows what the server reports, not what we hope.
usePolling(async () => {
  if (!domain.value || step.value === 1 || (verified.value && domain.value.certificate === 'active')) return
  domain.value = await unwrap(api.GET('/domains/{domainId}', { params: { path: { domainId: domain.value.id } } }))
}, 5000)
const stages = computed<Stage[]>(() => {
  const d = domain.value
  const ok = d?.verification.status === 'verified'
  const cert = d?.certificate === 'active'
  return [
    { id: 'domain', icon: Globe, label: t('cust.domain.flow_domain'), hint: d?.hostname, state: 'done' },
    { id: 'entry', icon: PencilLine, label: t('cust.domain.flow_entry'), hint: t('cust.domain.flow_entry_hint'), state: ok ? 'done' : 'now' },
    { id: 'server', icon: Server, label: t('cust.domain.flow_server'), hint: t('cust.domain.flow_server_hint'), state: ok ? 'done' : 'wait' },
    { id: 'cert', icon: Lock, label: t('cust.domain.flow_cert'), hint: t('cust.domain.flow_cert_hint'), state: cert ? 'done' : ok ? 'now' : 'wait' },
    { id: 'online', icon: Rocket, label: t('cust.domain.flow_online'), state: ok && cert ? 'done' : 'wait' },
  ]
})
const typeHelp = (type: string) => t(type === 'TXT' ? 'cust.domain.type_txt' : type === 'CNAME' ? 'cust.domain.type_cname' : 'cust.domain.type_a')
const waiting = computed(() => step.value === 3 && !checked.value)

const records = computed(() => {
  const d = domain.value
  if (!d) return []
  return [
    ...(d.verification.txtName && d.verification.txtValue ? [{ id: 'txt', type: 'TXT', name: d.verification.txtName, value: d.verification.txtValue }] : []),
    { id: 'target', type: d.dnsTarget.type, name: d.hostname, value: d.dnsTarget.value },
  ]
})
const steps = computed(() => [t('cust.domain.step_address'), t('cust.domain.step_enter'), t('cust.domain.step_check')])
</script>

<template>
  <WizardShell :steps="steps" :current="step">
    <form v-if="step === 1" id="dc" class="form" @submit.prevent="create">
      <StepIntro :what="t('cust.domain.intro1')" :after="t('cust.domain.intro1_after')" />
      <TextField v-model="hostname" :label="t('cust.domain.address')" :hint="t('cust.domain.address_hint')" :help="t('cust.domain.address_help')" :example="t('cust.domain.address_example')" :placeholder="t('cust.domain.address_example')" required autocomplete="off" />
      <SelectField v-if="subs.length > 1" v-model="subscriptionId" :label="t('cust.new.where')" :help="t('cust.new.where_help')" :options="subs" required @update:model-value="loadServices" />
      <SelectField v-if="services.length" v-model="serviceId" :label="t('cust.domain.target')" :options="services" :hint="t('cust.domain.target_hint')" :help="t('cust.domain.target_help')" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </form>

    <div v-else-if="step === 2 && domain" class="stack">
      <StepIntro :what="t('cust.domain.enter_intro', { name: domain.hostname })" :after="t('cust.domain.intro2_after')" />
      <ProgressMap :stages="stages" :label="t('cust.domain.flow_label')" />
      <h3 class="how-h">{{ t('cust.domain.where') }}</h3>
      <ol class="how">
        <li>{{ t('cust.domain.how_1') }}</li>
        <li>{{ t('cust.domain.how_2') }}</li>
        <li>{{ t('cust.domain.how_3') }}</li>
      </ol>
      <details class="other">
        <summary>{{ t('cust.domain.other_title') }}</summary>
        <ul>
          <li>{{ t('cust.domain.other_1') }}</li>
          <li>{{ t('cust.domain.other_2') }}</li>
          <li>{{ t('cust.domain.other_3') }}</li>
          <li>{{ t('cust.domain.other_4') }}</li>
        </ul>
      </details>
      <div v-for="(r, i) in records" :key="r.id" class="rec">
        <h3>{{ t('cust.domain.entry', { n: i + 1 }) }}: {{ t(r.id === 'txt' ? 'cust.domain.entry_proof' : 'cust.domain.entry_link') }}</h3>
        <p class="small muted">{{ t(r.id === 'txt' ? 'cust.domain.entry_proof_hint' : 'cust.domain.entry_link_hint') }}</p>
        <p class="small tyhelp"><strong>{{ t('cust.domain.what_type', { type: r.type }) }}</strong> {{ typeHelp(r.type) }}</p>
        <CopyField :label="t('cust.domain.f_type')" :value="r.type" />
        <CopyField :label="t('cust.domain.f_name')" :value="r.name" />
        <CopyField :label="t('cust.domain.f_value')" :value="r.value" multiline />
      </div>
      <p class="small muted">{{ t('cust.domain.wait_hint') }}</p>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </div>

    <div v-else-if="domain" class="done" aria-live="polite">
      <ProgressMap class="wide" :stages="stages" :label="t('cust.domain.flow_label')" />
      <template v-if="waiting">
        <Loader2 :size="40" class="spin" aria-hidden="true" />
        <p class="big">{{ t('cust.domain.checking') }}</p>
      </template>
      <template v-else-if="verified">
        <PartyPopper :size="40" class="good" aria-hidden="true" />
        <p class="big">{{ t('cust.domain.connected', { name: domain.hostname }) }}</p>
        <p class="muted">{{ t('cust.domain.connected_hint') }}</p>
      </template>
      <template v-else>
        <Hourglass :size="40" class="wait" aria-hidden="true" />
        <p class="big">{{ t('cust.domain.not_yet') }}</p>
        <p class="muted">{{ t('cust.domain.not_yet_hint') }}</p>
      </template>
    </div>

    <template #actions>
      <template v-if="step === 1">
        <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
        <Button type="submit" form="dc" variant="primary" :icon="ArrowRight" :busy="busy" :disabled="!hostname || !subscriptionId">{{ t('common.next') }}</Button>
      </template>
      <template v-else-if="step === 2">
        <Button variant="ghost" @click="emit('close')">{{ t('cust.domain.later') }}</Button>
        <Button variant="primary" :icon="CheckCircle2" :busy="busy" @click="check">{{ t('cust.domain.did_it') }}</Button>
      </template>
      <template v-else-if="!waiting && verified">
        <span />
        <Button variant="primary" @click="emit('close')">{{ t('cust.domain.done') }}</Button>
      </template>
      <template v-else-if="!waiting">
        <Button variant="ghost" :icon="ArrowLeft" @click="step = 2">{{ t('cust.domain.show_steps_again') }}</Button>
        <Button variant="primary" @click="emit('close')">{{ t('cust.domain.done_later') }}</Button>
      </template>
    </template>
  </WizardShell>
</template>

<style scoped>
.how-h { font-size: var(--fs); margin: var(--sp-2) 0 0; }
.wide { width: 100%; text-align: left; }
.tyhelp { margin: 0; }
.other { border: 1px solid var(--border); border-radius: var(--radius); padding: 0 var(--sp-4); }
.other summary { min-height: var(--touch); display: flex; align-items: center; justify-content: space-between; cursor: pointer; font-weight: 600; list-style: none; }
.other summary::after { content: '+'; font-size: var(--fs-l); }
.other[open] summary::after { content: '–'; }
.other ul { margin: 0 0 var(--sp-3); padding-left: 1.2rem; display: grid; gap: var(--sp-2); }
.how { margin: 0; padding-left: 1.3rem; display: grid; gap: var(--sp-2); }
.rec { display: grid; gap: var(--sp-2); padding: var(--sp-4); border-radius: var(--radius); background: var(--surface-2); border: 1px solid var(--border); }
.rec h3 { font-size: var(--fs); }
.rec p { margin: 0; }
.done { display: grid; justify-items: center; text-align: center; gap: var(--sp-3); padding: var(--sp-4) 0; }
.big { font-size: var(--fs-l); font-weight: 600; margin: 0; }
.done p { margin: 0; max-width: 30rem; }
.good { color: var(--ok); } .wait { color: var(--warn); }
.spin { color: var(--accent); animation: spin 1.2s linear infinite; }
@media (prefers-reduced-motion: reduce) { .spin { animation: none; } }
@keyframes spin { to { transform: rotate(360deg); } }
</style>
