<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap, query } from '@/composables/useApi'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/**
 * Project + environment choice (services, domains and backups hang on environments). Production is preselected.
 * `v-model` is the environment id; `project` (v-model:project) the project id. `subscriptionId` narrows the projects.
 */
const props = defineProps<{ modelValue: string; project?: string; subscriptionId?: string; simple?: boolean; onlyActive?: boolean; compact?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [id: string]; 'update:project': [id: string]; change: [value: { project?: S['Project']; environment?: S['Environment'] }] }>()
const { t } = useI18n()

const projects = ref<S['Project'][]>([])
const environments = ref<S['Environment'][]>([])
const projectId = ref(props.project ?? '')
const loading = ref(true)

const projectOptions = computed(() => projects.value.map((p) => ({ value: p.id, label: p.subscriptionName && !props.subscriptionId ? `${p.name} (${p.subscriptionName})` : p.name })))
const envOptions = computed(() => environments.value.map((e) => ({ value: e.id, label: `${e.name} · ${t(`environment.kind.${e.kind}`)}` })))

async function loadProjects() {
  const res = await unwrap(api.GET('/projects', { params: { query: query({ perPage: 100, sort: 'name', ...(props.subscriptionId ? { subscriptionId: props.subscriptionId } : {}) }) } })).catch(() => null)
  projects.value = (res?.items ?? []).filter((p) => !props.onlyActive || p.status === 'active')
  if (!projectId.value || !projects.value.some((p) => p.id === projectId.value)) projectId.value = projects.value[0]?.id ?? ''
  loading.value = false
  await loadEnvironments()
}

async function loadEnvironments() {
  environments.value = []
  if (!projectId.value) { emit('update:project', ''); emit('update:modelValue', ''); return }
  emit('update:project', projectId.value)
  const res = await unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: projectId.value } } })).catch(() => null)
  environments.value = (res?.items ?? []).filter((e) => e.status !== 'pending_deletion' && e.status !== 'deleting')
  const keep = environments.value.find((e) => e.id === props.modelValue)
  const pick = keep ?? environments.value.find((e) => e.kind === 'production') ?? environments.value[0]
  emit('update:modelValue', pick?.id ?? '')
}

watch(() => props.subscriptionId, () => { void loadProjects() })
watch(() => props.modelValue, () => announce())
function announce() {
  emit('change', { project: projects.value.find((p) => p.id === projectId.value), environment: environments.value.find((e) => e.id === props.modelValue) })
}
function setProject(id: string) { projectId.value = id; void loadEnvironments() }
onMounted(loadProjects)
</script>

<template>
  <div v-if="!compact || projects.length > 1 || environments.length > 1" class="form-row">
    <SelectField
      v-if="!compact || projects.length > 1"
      :model-value="projectId" :label="t('envpicker.project')" :options="projectOptions" :disabled="loading" required :empty="t('common.choose')"
      :hint="simple ? t('envpicker.project_hint.simple') : t('envpicker.project_hint')" :help="t('envpicker.project_help')" :example="t('envpicker.project_example')"
      @update:model-value="setProject"
    />
    <SelectField
      v-if="!compact || environments.length > 1"
      :model-value="modelValue" :label="t('envpicker.environment')" :options="envOptions" :disabled="!envOptions.length" required
      :hint="simple ? t('envpicker.environment_hint.simple') : t('envpicker.environment_hint')" :help="t('envpicker.environment_help')" :example="t('envpicker.environment_example')"
      @update:model-value="(v) => emit('update:modelValue', v)"
    />
  </div>
</template>
