<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { invalidateSubscriptions } from '@/api/lists'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import type { Job } from '@/api/types'

/** Creates a subscription (asynchronous: shows job progress, then reports the new id). Operators pick the customer; members book for their own. */
const props = defineProps<{ customerId?: string }>()
const emit = defineEmits<{ close: []; created: [subscriptionId: string] }>()
const { t } = useI18n()
const { me, isOperator } = useAuth()

const plans = ref<Option[]>([])
const nodes = ref<Option[]>([])
const form = reactive({
  customerId: props.customerId ?? me.value?.memberships.find((m) => m.scope === 'customer')?.id ?? '',
  planId: '',
  name: '',
  nodeId: '',
})
const busy = ref(false)
const error = ref('')
const jobId = ref('')

onMounted(async () => {
  try {
    // Customers only see (and may book) self-service plans; operators see all of them.
    const p = await unwrap(api.GET('/plans', { params: { query: query({ perPage: 100, sort: 'name' }) } }))
    plans.value = p.items.filter((x) => isOperator.value || x.selfService).map((x) => ({ value: x.id, label: x.name }))
    if (isOperator.value) {
      const n = await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100, role: 'web' }) } }))
      nodes.value = n.items.map((x) => ({ value: x.id, label: x.name }))
    }
  } catch (e) { error.value = errorMessage(e) }
})

const valid = computed(() => form.customerId && form.planId && form.name.trim().length >= 2)

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const job = await unwrap(api.POST('/subscriptions', { body: { customerId: form.customerId, planId: form.planId, name: form.name.trim(), ...(form.nodeId ? { nodeId: form.nodeId } : {}) } }))
    jobId.value = (job as Job).id
    invalidateSubscriptions()
    created.value = (job as Job).resource?.id ?? ''
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const created = ref('')
function done(job: Job) {
  if (job.status === 'succeeded') emit('created', job.resource?.id ?? created.value)
}
</script>

<template>
  <FormDialog :title="t('subscriptions.new')" :busy="busy" :error="error" :disabled="!valid || !!jobId" :submit-label="t('subscriptions.create')" @close="emit('close')" @submit="submit">
    <EntityPicker
      v-if="isOperator && !customerId" v-model="form.customerId" kind="customer" :label="t('subscriptions.customer')" :hint="t('subscriptions.customer_hint')" :help="t('subscriptions.customer_help')"
      :example="t('subscriptions.customer_example')" :empty="t('common.choose')" required
    />
    <TextField v-model="form.name" :label="t('subscriptions.name')" :example="t('subscriptions.name_example')" :hint="t('subscriptions.name_hint')" required />
    <SelectField v-model="form.planId" :label="t('subscriptions.plan')" :hint="t('subscriptions.plan_hint')" :help="t('subscriptions.plan_help')" :options="plans" :empty="t('common.choose')" required />
    <SelectField v-if="isOperator" v-model="form.nodeId" :label="t('subscriptions.server')" :options="nodes" :empty="t('subscriptions.server_auto')" :hint="t('subscriptions.server_hint')" />
    <JobProgress v-if="jobId" :job-id="jobId" @done="done" />
  </FormDialog>
</template>
