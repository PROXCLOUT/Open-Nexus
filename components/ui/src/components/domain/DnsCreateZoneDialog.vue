<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import CopyField from '@/components/ui/CopyField.vue'
import Button from '@/components/ui/Button.vue'
import type { Domain, Job } from '@/api/types'

/**
 * "DNS hier verwalten": creates the zone for this domain (`createDnsZone`, asynchronous). The server links it to the domain
 * (`Domain.dnsZoneId`); afterwards the records are edited right on the domain. If the zone lives with us, the customer
 * must point the name servers at the registrar to us: they are shown at the end (nothing to do for `external` providers).
 */
const props = defineProps<{ domain: Domain; simple?: boolean }>()
const emit = defineEmits<{ close: []; created: [] }>()
const { t } = useI18n()
const { isOperator } = useAuth()

const providers = ref<Option[]>([])
const providerId = ref('')
const applyTemplate = ref(true)
const busy = ref(false)
const error = ref('')
const jobId = ref('')
const finished = ref<Job>()

onMounted(async () => {
  if (!isOperator.value) return
  try {
    const res = await unwrap(api.GET('/dns/providers', { params: { query: query({ perPage: 50, sort: 'name' }) } }))
    providers.value = res.items.filter((p) => p.type !== 'manual').map((p) => ({ value: p.id, label: p.isDefault ? t('dns.create.default_provider', { name: p.name }) : p.name }))
  } catch { /* the default provider is used */ }
})

const nameservers = computed(() => (Array.isArray(finished.value?.result?.nameservers) ? (finished.value?.result?.nameservers as string[]) : []))

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/dns/zones', { body: { domain: props.domain.hostname, subscriptionId: props.domain.subscriptionId, applyTemplate: applyTemplate.value, dnssec: false, ...(providerId.value ? { providerId: providerId.value } : {}) } }))) as Job
    jobId.value = job.id
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function done(job: Job) {
  finished.value = job
  if (job.status === 'succeeded') emit('created')
}
</script>

<template>
  <FormDialog :title="t('dns.create.title', { hostname: domain.hostname })" :submit-label="t('dns.create.submit')" :busy="busy" :error="error" :hide-submit="!!jobId" @close="emit('close')" @submit="submit">
    <template v-if="!jobId">
      <StepIntro :what="simple ? t('dns.create.what.simple') : t('dns.create.what')" :next="simple ? t('dns.create.next.simple') : t('dns.create.next')" />
      <SelectField
        v-if="providers.length > 1" v-model="providerId" :label="t('dns.create.provider')" :options="providers" :empty="t('dns.create.provider_default')"
        :hint="t('dns.create.provider_hint')" :help="t('dns.create.provider_help')" :example="t('dns.create.provider_example')"
      />
      <Switch v-model="applyTemplate" :label="t('dns.create.template')" :hint="t('dns.create.template_hint')" :help="t('dns.create.template_help')" />
    </template>
    <template v-else>
      <JobProgress :job-id="jobId" @done="done" />
      <template v-if="finished?.status === 'succeeded'">
        <p>{{ nameservers.length ? t('dns.create.set_ns') : t('dns.create.ready') }}</p>
        <ul v-if="nameservers.length" class="plain ns"><li v-for="n in nameservers" :key="n"><CopyField :value="n" :label="t('dns.zone.nameserver')" /></li></ul>
        <div><Button variant="primary" @click="emit('close')">{{ t('common.close') }}</Button></div>
      </template>
    </template>
  </FormDialog>
</template>

<style scoped>
.ns { display: grid; gap: var(--sp-2); }
</style>
