<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, ShieldCheck } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { allSubscriptions } from '@/api/lists'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import type { Domain, Job } from '@/api/types'

/** Add-domain wizard: 1 name and target, 2 DNS records with copy buttons, 3 verify. */
const props = defineProps<{ subscriptionId?: string; serviceId?: string }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const step = ref(1)
const hostname = ref('')
const subscriptionId = ref(props.subscriptionId ?? '')
const serviceId = ref(props.serviceId ?? '')
const subs = ref<Option[]>([])
const services = ref<Option[]>([])
const busy = ref(false)
const error = ref('')
const domain = ref<Domain>()
const jobId = ref('')
const verified = ref(false)

onMounted(async () => {
  if (!props.subscriptionId) subs.value = (await allSubscriptions().catch(() => [])).map((s) => ({ value: s.id, label: s.name }))
  await loadServices()
})
async function loadServices() {
  services.value = []
  if (!props.serviceId) serviceId.value = ''
  if (!subscriptionId.value) return
  try {
    const res = await unwrap(api.GET('/subscriptions/{subscriptionId}/services', { params: { path: { subscriptionId: subscriptionId.value }, query: query({ perPage: 100 }) } }))
    services.value = res.items.filter((s) => s.kind !== 'database').map((s) => ({ value: s.id, label: s.name }))
  } catch { /* target can be chosen later */ }
}

async function create() {
  busy.value = true
  error.value = ''
  try {
    domain.value = await unwrap(api.POST('/subscriptions/{subscriptionId}/domains', {
      params: { path: { subscriptionId: subscriptionId.value } }, body: { hostname: hostname.value.trim().toLowerCase(), serviceId: serviceId.value || null },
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
      <SelectField v-if="!props.subscriptionId" v-model="subscriptionId" :label="t('domains.subscription')" :options="subs" :empty="t('common.choose')" required @update:model-value="loadServices" />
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
      <p v-else-if="domain.verification.status !== 'pending'" class="err">{{ t('domains.verify_failed', { hostname: domain.hostname }) }}</p>
      <p class="row"><ShieldCheck :size="16" aria-hidden="true" /> <StatusBadge kind="verification" :value="domain.verification.status" /> <StatusBadge kind="certificate" :value="domain.certificate" /></p>
    </div>

    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ step === 3 && verified ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="step === 1" variant="primary" type="submit" form="dw" :busy="busy" :disabled="!hostname || !subscriptionId">{{ t('common.next') }}</Button>
      <Button v-if="step === 2" variant="primary" :busy="busy" @click="verify">{{ t('domains.check_now') }}</Button>
      <Button v-if="step === 3 && !verified" @click="step = 2">{{ t('common.back') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.rec { display: grid; gap: var(--sp-2); padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
.okline { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
</style>
