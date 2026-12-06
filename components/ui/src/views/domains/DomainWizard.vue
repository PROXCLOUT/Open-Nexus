<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { listServices } from '@/api/lists'
import EnvironmentPicker from '@/components/domain/EnvironmentPicker.vue'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import type { Domain, Job } from '@/api/types'

/** Add-domain wizard: 1 name and target, 2 DNS records with copy buttons, 3 verify. */
const props = defineProps<{ subscriptionId?: string; environmentId?: string; serviceId?: string }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const step = ref(1)
const hostname = ref('')
const environmentId = ref(props.environmentId ?? '')
const serviceId = ref(props.serviceId ?? '')
const services = ref<Option[]>([])
const busy = ref(false)
const error = ref('')
const domain = ref<Domain>()
const jobId = ref('')
const verified = ref(false)
// why the proof is still missing (job result of `domain.verify`: `txt_missing`, `txt_mismatch`, `expired`) and the certificate poll after the proof
const reason = ref('')
const checked = ref(false)
const CERT_POLL_MS = 4000
const CERT_POLL_MAX = 45 // about 3 minutes
let certTimer: ReturnType<typeof setInterval> | undefined
let certTries = 0
function stopCertPoll() { clearInterval(certTimer); certTimer = undefined }
function pollCertificate() {
  stopCertPoll()
  certTries = 0
  certTimer = setInterval(async () => {
    if (!domain.value || ++certTries > CERT_POLL_MAX) return stopCertPoll()
    try { domain.value = await unwrap(api.GET('/domains/{domainId}', { params: { path: { domainId: domain.value.id } } })) } catch { return }
    if (domain.value.certificate !== 'pending') { stopCertPoll(); emit('changed') }
  }, CERT_POLL_MS)
}
onBeforeUnmount(stopCertPoll)

watch(environmentId, () => { void loadServices() })
async function loadServices() {
  services.value = []
  if (!props.serviceId) serviceId.value = ''
  if (!environmentId.value) return
  try {
    const res = await listServices({ environmentId: environmentId.value, perPage: 100, sort: 'name' })
    services.value = res.items.filter((s) => s.kind !== 'database').map((s) => ({ value: s.id, label: s.name }))
  } catch { /* target can be chosen later */ }
}

async function create() {
  busy.value = true
  error.value = ''
  try {
    domain.value = await unwrap(api.POST('/environments/{environmentId}/domains', {
      params: { path: { environmentId: environmentId.value } }, body: { hostname: hostname.value.trim().toLowerCase(), serviceId: serviceId.value || null },
    }))
    step.value = 2
    emit('changed')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
async function verify() {
  if (!domain.value) return
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/domains/{domainId}/verify', { params: { path: { domainId: domain.value.id } } }))) as Job
    jobId.value = job.id
    reason.value = ''
    checked.value = false
    step.value = 3
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
async function done(job: Job) {
  if (job.status !== 'succeeded' || !domain.value) return
  try { domain.value = await unwrap(api.GET('/domains/{domainId}', { params: { path: { domainId: domain.value.id } } })) } catch { /* shows the last known state */ }
  verified.value = domain.value?.verification.status === 'verified'
  reason.value = verified.value ? '' : String((job.result as { reason?: string } | null)?.reason ?? '')
  checked.value = true
  verified.value && domain.value?.certificate === 'pending' && pollCertificate()
  emit('changed')
}
const records = computed(() => {
  const d = domain.value
  if (!d) return []
  return [
    ...(d.verification.txtName && d.verification.txtValue ? [{ id: 'txt', type: 'TXT', name: d.verification.txtName, value: d.verification.txtValue }] : []),
    { id: 'target', type: d.dnsTarget.type, name: d.hostname, value: d.dnsTarget.value },
  ]
})
</script>

<template>
  <Dialog :title="t('domains.add')" size="l" @close="emit('close')">
    <p class="muted small">{{ t('common.step', { current: step, total: 3 }) }}</p>

    <form v-if="step === 1" id="dw" class="form" @submit.prevent="create">
      <TextField v-model="hostname" :label="t('domains.hostname')" :hint="t('domains.hostname_hint')" :placeholder="'example.com'" required />
      <EnvironmentPicker v-if="!props.environmentId" v-model="environmentId" :subscription-id="props.subscriptionId" only-active />
      <SelectField v-model="serviceId" :label="t('domains.service')" :options="services" :empty="t('domains.service_later')" :hint="t('domains.service_hint')" />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </form>

    <div v-else-if="step === 2 && domain" class="stack">
      <p>{{ t('domains.dns_intro', { hostname: domain.hostname }) }}</p>
      <div v-for="r in records" :key="r.id" class="rec">
        <h3>{{ r.id === 'txt' ? t('domains.record_txt') : t('domains.record_target') }}</h3>
        <p class="small muted">{{ r.id === 'txt' ? t('domains.record_txt_hint') : t('domains.record_target_hint') }}</p>
        <div class="form-row">
          <CopyField :label="t('domains.rec_type')" :value="r.type" />
          <CopyField :label="t('domains.rec_name')" :value="r.name" />
        </div>
        <CopyField :label="t('domains.rec_value')" :value="r.value" />
      </div>
      <p class="small muted">{{ t('domains.dns_wait') }}</p>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </div>

    <div v-else-if="domain" class="stack">
      <JobProgress :job-id="jobId" @done="done" />
      <p v-if="verified" class="okline"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('domains.verified_text', { hostname: domain.hostname }) }}</p>
      <div v-else-if="checked" class="err" role="alert">
        <p>{{ t(domain.verification.status === 'failed' ? 'domains.verify_failed' : 'domains.verify_pending', { hostname: domain.hostname }) }}</p>
        <p v-if="reason" data-test="verify-reason">{{ t(`domains.verify_reason.${reason}`, { name: domain.verification.txtName ?? '' }) }}</p>
      </div>
      <p v-if="verified && domain.certificate === 'pending'" class="small muted" role="status" data-test="cert-poll">{{ t('domains.cert_waiting') }}</p>
      <p v-else-if="verified && domain.certificate === 'active'" class="okline" data-test="cert-active"><CheckCircle2 :size="18" aria-hidden="true" /> {{ t('domains.cert_active', { hostname: domain.hostname }) }}</p>
      <p v-else-if="verified && domain.certificate === 'failed'" class="err" role="alert">{{ t('domains.cert_failed') }}</p>
      <p class="row"><ShieldCheck :size="16" aria-hidden="true" /> <StatusBadge kind="verification" :value="domain.verification.status" /> <StatusBadge kind="certificate" :value="domain.certificate" /></p>
    </div>

    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ step === 3 && verified ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="step === 1" variant="primary" type="submit" form="dw" :busy="busy" :disabled="!hostname || !environmentId">{{ t('common.next') }}</Button>
      <Button v-if="step === 2" variant="primary" :busy="busy" @click="verify">{{ t('domains.check_now') }}</Button>
      <Button v-if="step === 3 && !verified" @click="step = 2">{{ t('common.back') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.rec { display: grid; gap: var(--sp-2); padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
</style>
