<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, KeyRound, ShieldCheck, Plus, CheckCircle2, CircleDashed, AlertTriangle } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { usePolling } from '@/composables/usePolling'
import { hostnameProblem, normalizeHostname } from '@/utils/hostname'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import CopyField from '@/components/ui/CopyField.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import PlanSteps from '@/components/domain/PlanSteps.vue'
import type { Job, Plan, S } from '@/api/types'

/**
 * "Domain verbinden" (ADR-0019): 1 domain, 2 DNS provider (or manual, "+ Neu" creates one), 3 check (the plan), 4 live: wildcard record and
 * certificate with the real job and the real state of the server domain. A wildcard (`*.apps.example.com`) covers ONE level: that is the
 * reason for the name pattern `<name>.<domain>` (Cloudflare Universal SSL covers a single label).
 */
const props = defineProps<{ nodeId: string }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const MANUAL = 'manual'
const step = ref(1)
const form = reactive({ hostname: '', provider: MANUAL, zone: '', customerSelectable: false, isDefault: false })
const touched = ref(false)
const busy = ref(false)
const error = ref('')
const plan = ref<Plan>()
const jobId = ref('')
const finished = ref<Job>()
const domain = ref<S['ServerDomain']>()

const hostname = computed(() => normalizeHostname(form.hostname))
const problem = computed(() => hostnameProblem(hostname.value))
const hostError = computed(() => (touched.value && problem.value ? t(`serverdomains.err.${problem.value}`) : ''))
const example = computed(() => `web-myproject.${hostname.value || 'apps.example.com'}`)

// providers
const providers = ref<S['DnsProvider'][]>([])
const creating = ref(false)
const newProvider = reactive({ name: '', type: 'cloudflare', apiToken: '', accountId: '' })
const providerError = ref('')
const providerBusy = ref(false)
const options = computed<Option[]>(() => [
  { value: MANUAL, label: t('serverdomains.provider_manual') },
  ...providers.value.filter((p) => p.type !== 'manual').map((p) => ({ value: p.id, label: `${p.name} (${p.type})` })),
])
async function loadProviders() {
  try { providers.value = (await unwrap(api.GET('/dns/providers', { params: { query: query({ perPage: 50, sort: 'name' }) } }))).items } catch { /* manual stays available */ }
}
onMounted(loadProviders)
async function createProvider() {
  providerBusy.value = true
  providerError.value = ''
  try {
    const created = await unwrap(api.POST('/dns/providers', { body: { name: newProvider.name.trim(), type: newProvider.type as S['DnsProviderInput']['type'], apiToken: newProvider.apiToken, accountId: newProvider.type === 'cloudflare' ? newProvider.accountId.trim() || null : null, isDefault: false } }))
    await loadProviders()
    form.provider = created.id
    creating.value = false
    newProvider.name = ''
    newProvider.apiToken = ''
    newProvider.accountId = ''
  } catch (e) { providerError.value = errorMessage(e) } finally { providerBusy.value = false }
}

const body = (confirm: boolean) => ({
  hostname: hostname.value,
  dnsProviderId: form.provider === MANUAL ? null : form.provider,
  ...(form.zone.trim() ? { zone: form.zone.trim().toLowerCase() } : {}),
  customerSelectable: form.customerSelectable,
  isDefault: form.isDefault,
  confirm,
})

function toProvider() {
  touched.value = true
  if (!problem.value) step.value = 2
}
async function toCheck() {
  busy.value = true
  error.value = ''
  try {
    plan.value = (await unwrap(api.POST('/system/nodes/{nodeId}/domains', { params: { path: { nodeId: props.nodeId } }, body: body(false) }))) as Plan
    step.value = 3
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
async function start() {
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/system/nodes/{nodeId}/domains', { params: { path: { nodeId: props.nodeId } }, body: body(true) }))) as Job
    jobId.value = job.id
    step.value = 4
    emit('changed')
    await refresh(job.resource?.id)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function jobDone(job: Job) {
  finished.value = job
  void refresh(job.resource?.id)
  emit('changed')
}
async function refresh(id?: string) {
  const sid = id ?? domain.value?.id
  if (!sid) return
  try { domain.value = await unwrap(api.GET('/server-domains/{serverDomainId}', { params: { path: { serverDomainId: sid } } })) } catch { /* the next poll tries again */ }
}
// the state goes on after the job: the proof, the certificate
const { stop } = usePolling(async () => {
  if (step.value !== 4) return
  await refresh()
  if (domain.value && ['ready', 'error'].includes(domain.value.status)) stop()
}, 4000)

const flow = computed<HowStep[]>(() => [
  { id: 'proof', label: t('serverdomains.flow.proof'), hint: t('serverdomains.flow.proof_hint'), icon: KeyRound },
  { id: 'record', label: t('serverdomains.flow.record'), hint: t('serverdomains.flow.record_hint'), icon: Globe },
  { id: 'certificate', label: t('serverdomains.flow.certificate'), hint: t('serverdomains.flow.certificate_hint'), icon: ShieldCheck },
  { id: 'ready', label: t('serverdomains.flow.ready'), hint: t('serverdomains.flow.ready_hint'), icon: CheckCircle2 },
])
const current = computed(() => {
  const d = domain.value
  if (!d) return 'proof'
  if (d.status === 'ready') return 'done'
  if (d.status === 'verifying' || d.status === 'pending') return 'proof'
  return (d.certificate?.status ?? 'none') === 'none' ? 'record' : 'certificate'
})
const waitingForProof = computed(() => domain.value?.status === 'verifying' && !!domain.value.verification?.txtName)
const manualRecord = computed(() => !!domain.value && domain.value.dnsProviderId == null)
</script>

<template>
  <Dialog :title="t('serverdomains.connect')" size="l" @close="emit('close')">
    <p class="small muted">{{ t('common.step', { current: step, total: 4 }) }}</p>
    <div class="stack">
      <template v-if="step === 1">
        <StepIntro :what="t('serverdomains.s1_what')" :next="t('serverdomains.s1_next')" />
        <form id="sdw1" class="form" @submit.prevent="toProvider">
          <TextField v-model="form.hostname" :label="t('serverdomains.hostname')" :hint="t('serverdomains.hostname_hint')" :help="t('serverdomains.hostname_help')" :example="t('serverdomains.hostname_example')" :error="hostError" required mono />
          <div class="explain" role="note">
            <p><strong>{{ t('serverdomains.wildcard_title') }}</strong></p>
            <p class="small">{{ t('serverdomains.wildcard_text') }}</p>
            <p class="small">{{ t('serverdomains.one_level_text') }}</p>
            <p class="small">{{ t('serverdomains.result_example') }} <code>{{ example }}</code></p>
          </div>
        </form>
      </template>

      <template v-else-if="step === 2">
        <StepIntro :what="t('serverdomains.s2_what')" :next="t('serverdomains.s2_next')" />
        <form id="sdw2" class="form" @submit.prevent="toCheck">
          <SelectField v-model="form.provider" :label="t('serverdomains.provider')" :options="options" :hint="t('serverdomains.provider_hint')" :help="t('serverdomains.provider_help')" :example="t('serverdomains.provider_example')" />
          <div><Button variant="ghost" size="s" :icon="Plus" @click="creating = true">{{ t('serverdomains.provider_new') }}</Button></div>
          <TextField v-if="form.provider !== MANUAL" v-model="form.zone" :label="t('serverdomains.zone')" :hint="t('serverdomains.zone_hint')" :help="t('serverdomains.zone_help')" :example="t('serverdomains.zone_example')" mono />
          <Switch v-model="form.customerSelectable" :label="t('serverdomains.customer_selectable')" :hint="t('serverdomains.customer_selectable_hint')" :help="t('serverdomains.customer_selectable_help')" />
          <Switch v-model="form.isDefault" :label="t('serverdomains.default')" :hint="t('serverdomains.default_hint')" :help="t('serverdomains.default_help')" />
          <p v-if="error" class="err" role="alert">{{ error }}</p>
        </form>
      </template>

      <template v-else-if="step === 3 && plan">
        <StepIntro :what="t('serverdomains.s3_what', { hostname })" :next="t('serverdomains.s3_next')" />
        <PlanSteps :plan="plan" />
        <p v-if="error" class="err" role="alert">{{ error }}</p>
      </template>

      <template v-else>
        <StepIntro :what="t('serverdomains.s4_what')" :next="t('serverdomains.s4_next')" />
        <HowItWorks :steps="flow" :current="current" :label="t('serverdomains.flow.title')" />
        <JobProgress :job-id="jobId" @done="jobDone" />
        <template v-if="domain">
          <p class="row"><strong>{{ domain.hostname }}</strong><StatusBadge kind="serverdomain" :value="domain.status" /></p>
          <div v-if="waitingForProof" class="box">
            <p><AlertTriangle :size="16" aria-hidden="true" /> {{ t('serverdomains.proof_wait') }}</p>
            <CopyField :label="t('serverdomains.txt_name')" :value="domain.verification?.txtName ?? ''" />
            <CopyField :label="t('serverdomains.txt_value')" :value="domain.verification?.txtValue ?? ''" />
            <p class="small muted">{{ t('serverdomains.proof_hint') }}</p>
          </div>
          <div v-if="manualRecord && domain.status !== 'ready'" class="box">
            <p>{{ t('serverdomains.record_manual', { wildcard: domain.wildcard }) }}</p>
            <CopyField :label="t('serverdomains.record_type', { type: domain.dnsTarget?.type ?? '' })" :value="domain.dnsTarget?.value ?? ''" />
          </div>
          <ul class="plain checks">
            <li><component :is="domain.record?.status === 'ok' ? CheckCircle2 : CircleDashed" :size="16" aria-hidden="true" /> {{ t('serverdomains.check.record', { state: t(`serverdomains.record.${domain.record?.status ?? 'unknown'}`) }) }}</li>
            <li><component :is="domain.certificate?.status === 'issued' ? CheckCircle2 : CircleDashed" :size="16" aria-hidden="true" /> {{ t('serverdomains.check.certificate', { state: t(`serverdomains.certificate.${domain.certificate?.status ?? 'none'}`) }) }}</li>
          </ul>
          <p v-if="domain.status === 'ready'" class="okline"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('serverdomains.ready', { example: domain.exampleAddress }) }}</p>
          <p v-else-if="domain.status === 'error' && domain.lastErrorCode" class="err" role="alert">{{ t(domain.lastErrorCode, { hostname: domain.hostname }) }}</p>
        </template>
      </template>
    </div>

    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ step === 4 ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="step > 1 && step < 4" variant="ghost" @click="step--">{{ t('common.back') }}</Button>
      <Button v-if="step === 1" variant="primary" type="submit" form="sdw1" :disabled="!form.hostname.trim()">{{ t('common.next') }}</Button>
      <Button v-else-if="step === 2" variant="primary" type="submit" form="sdw2" :busy="busy">{{ t('serverdomains.review') }}</Button>
      <Button v-else-if="step === 3" :variant="plan?.destructive ? 'danger' : 'primary'" :busy="busy" @click="start">{{ t('serverdomains.start') }}</Button>
    </template>
  </Dialog>

  <FormDialog v-if="creating" :title="t('serverdomains.provider_new')" :busy="providerBusy" :error="providerError" size="s" @close="creating = false" @submit="createProvider">
    <TextField v-model="newProvider.name" :label="t('serverdomains.provider_name')" :hint="t('serverdomains.provider_name_hint')" :example="t('serverdomains.provider_name_example')" required />
    <SelectField v-model="newProvider.type" :label="t('serverdomains.provider_type')" :options="[{ value: 'cloudflare', label: 'Cloudflare' }, { value: 'hetzner', label: 'Hetzner DNS' }]" :hint="t('serverdomains.provider_type_hint')" />
    <TextField v-model="newProvider.apiToken" type="password" autocomplete="off" :label="t('serverdomains.provider_token')" :hint="t('serverdomains.provider_token_hint')" :help="t('serverdomains.provider_token_help')" required />
    <TextField v-if="newProvider.type === 'cloudflare'" v-model="newProvider.accountId" mono :label="t('form.dnsProvider.accountId.label')" :hint="t('form.dnsProvider.accountId.hint')" :help="t('form.dnsProvider.accountId.help')" :example="t('form.dnsProvider.accountId.example')" />
  </FormDialog>
</template>

<style scoped>
.explain { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-1); background: var(--surface-2, transparent); }
.explain p { margin: 0; }
.box { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-2); }
.box p { margin: 0; display: flex; gap: var(--sp-2); align-items: center; }
.checks { display: grid; gap: var(--sp-1); }
.checks li { display: flex; gap: var(--sp-2); align-items: center; }
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
</style>
