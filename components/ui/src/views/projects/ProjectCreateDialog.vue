<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import type { Job, S } from '@/api/types'

/** Create a project in a subscription (asynchronous: a production environment with its own cell is set up). */
const props = defineProps<{ subscriptionId?: string }>()
const emit = defineEmits<{ close: []; created: [projectId: string] }>()
const { t } = useI18n()
const { isOperator, singleOwner } = useAuth()
/** Single-owner mode: no subscription to pick, the project goes straight into the internal one (`POST /projects`). */
const direct = computed(() => singleOwner.value && !props.subscriptionId)

const nodes = ref<Option[]>([])
const form = reactive({ subscriptionId: props.subscriptionId ?? '', name: '', slug: '', nodeId: '' })
const busy = ref(false)
const error = ref('')
const jobId = ref('')
const projectId = ref('')

onMounted(async () => {
  try {
    if (isOperator.value) {
      const n = await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100, role: 'web' }) } }))
      nodes.value = n.items.map((x) => ({ value: x.id, label: x.name }))
    }
  } catch (e) { error.value = errorMessage(e) }
})

const subscriptionOk = (x: S['Subscription']) => x.permissions.includes('project.create') || x.status === 'active'
const slugOk = computed(() => !form.slug || /^[a-z][a-z0-9-]{0,39}[a-z0-9]$/.test(form.slug))
// Why the submit button is disabled – shown under the form instead of a silently greyed-out button (found by the operator)
const blocker = computed(() => {
  if (!direct.value && !form.subscriptionId) return t('projects.blocked_subscription')
  if (form.name.trim().length < 2) return t('projects.blocked_name')
  if (!slugOk.value) return t('projects.blocked_slug')
  return ''
})
const valid = computed(() => blocker.value === '')

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const body = { name: form.name.trim(), ...(form.slug ? { slug: form.slug } : {}), ...(form.nodeId ? { nodeId: form.nodeId } : {}) }
    const job = (await unwrap(direct.value ? api.POST('/projects', { body }) : api.POST('/subscriptions/{subscriptionId}/projects', { params: { path: { subscriptionId: form.subscriptionId } }, body }))) as Job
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
      <EntityPicker
        v-if="!subscriptionId && !direct" v-model="form.subscriptionId" kind="subscription" required :label="t('projects.subscription')" :empty="t('common.choose')" :filter="subscriptionOk"
        :hint="t('projects.subscription_hint')" :help="t('projects.subscription_help')" :example="t('projects.subscription_example')"
        @loaded="(l) => { if (!form.subscriptionId && l.length === 1) form.subscriptionId = (l[0] as { id: string }).id }"
      />
      <TextField v-model="form.name" required :label="t('project.name')" :hint="t('project.name_hint')" :help="t('project.name_help')" :example="t('project.name_example')" />
      <TextField v-model="form.slug" mono :error="slugOk ? '' : t('projects.blocked_slug')" :label="t('project.slug')" :hint="t('project.slug_hint_optional')" :help="t('project.slug_help')" :example="t('project.slug_example')" />
      <SelectField
        v-if="isOperator" v-model="form.nodeId" :label="t('projects.server')" :options="nodes" :empty="t('projects.server_auto')" :hint="t('projects.server_hint')"
        :help="t('projects.server_help')" :example="t('projects.server_example')"
      />
      <p v-if="blocker" class="small muted" role="status" data-test="project-create-blocker">{{ blocker }}</p>
    </template>
    <JobProgress v-else :job-id="jobId" @done="done" />
  </FormDialog>
</template>
