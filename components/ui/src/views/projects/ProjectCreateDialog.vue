<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import type { Job } from '@/api/types'

/** Create a project in a subscription (asynchronous: a production environment with its own cell is set up). */
const props = defineProps<{ subscriptionId?: string }>()
const emit = defineEmits<{ close: []; created: [projectId: string] }>()
const { t } = useI18n()
const { isOperator } = useAuth()

const subscriptions = ref<Option[]>([])
const nodes = ref<Option[]>([])
const form = reactive({ subscriptionId: props.subscriptionId ?? '', name: '', slug: '', nodeId: '' })
const busy = ref(false)
const error = ref('')
const jobId = ref('')
const projectId = ref('')

onMounted(async () => {
  try {
    if (!props.subscriptionId) {
      const s = await unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, sort: 'name' }) } }))
      subscriptions.value = s.items.filter((x) => x.permissions.includes('project.create') || x.status === 'active').map((x) => ({ value: x.id, label: x.customerName ? `${x.name} (${x.customerName})` : x.name }))
      if (!form.subscriptionId && subscriptions.value.length === 1) form.subscriptionId = subscriptions.value[0].value
    }
    if (isOperator.value) {
      const n = await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100, role: 'web' }) } }))
      nodes.value = n.items.map((x) => ({ value: x.id, label: x.name }))
    }
  } catch (e) { error.value = errorMessage(e) }
})

const valid = computed(() => form.subscriptionId && form.name.trim().length >= 2 && (!form.slug || /^[a-z][a-z0-9-]{0,39}[a-z0-9]$/.test(form.slug)))

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const body = { name: form.name.trim(), ...(form.slug ? { slug: form.slug } : {}), ...(form.nodeId ? { nodeId: form.nodeId } : {}) }
    const job = (await unwrap(api.POST('/subscriptions/{subscriptionId}/projects', { params: { path: { subscriptionId: form.subscriptionId } }, body }))) as Job
    jobId.value = job.id
    projectId.value = job.resource?.id ?? ''
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function done(job: Job) { if (job.status === 'succeeded') emit('created', job.resource?.id ?? projectId.value) }
</script>

<template>
  <FormDialog :title="t('projects.create')" :submit-label="t('projects.create_submit')" :busy="busy" :error="error" :disabled="!valid || !!jobId" :hide-submit="!!jobId" @close="emit('close')" @submit="submit">
    <template v-if="!jobId">
      <StepIntro :what="t('projects.create_what')" :next="t('projects.create_next')" />
      <SelectField
        v-if="!subscriptionId" v-model="form.subscriptionId" required :label="t('projects.subscription')" :options="subscriptions" :empty="t('common.choose')"
        :hint="t('projects.subscription_hint')" :help="t('projects.subscription_help')" :example="t('projects.subscription_example')"
      />
      <TextField v-model="form.name" required :label="t('project.name')" :hint="t('project.name_hint')" :help="t('project.name_help')" :example="t('project.name_example')" />
      <TextField v-model="form.slug" mono :label="t('project.slug')" :hint="t('project.slug_hint_optional')" :help="t('project.slug_help')" :example="t('project.slug_example')" />
      <SelectField
        v-if="isOperator" v-model="form.nodeId" :label="t('projects.server')" :options="nodes" :empty="t('projects.server_auto')" :hint="t('projects.server_hint')"
        :help="t('projects.server_help')" :example="t('projects.server_example')"
      />
    </template>
    <JobProgress v-else :job-id="jobId" @done="done" />
  </FormDialog>
</template>
