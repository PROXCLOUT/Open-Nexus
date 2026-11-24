<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import type { S } from '@/api/types'

/**
 * Project + environment choice (services, domains and backups hang on environments). Production is preselected.
 * `v-model` is the environment id; `project` (v-model:project) the project id. `subscriptionId` narrows the projects.
 * Both choices end in "+ Neu …" (new project / new environment) through EntityPicker.
 */
const props = defineProps<{ modelValue: string; project?: string; subscriptionId?: string; simple?: boolean; onlyActive?: boolean; compact?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [id: string]; 'update:project': [id: string]; change: [value: { project?: S['Project']; environment?: S['Environment'] }] }>()
const { t } = useI18n()

const projectId = ref(props.project ?? '')
const projects = ref<S['Project'][]>([])
const environments = ref<S['Environment'][]>([])

const projectFilter = (p: S['Project']) => !props.onlyActive || p.status === 'active'
const envFilter = (e: S['Environment']) => e.status !== 'pending_deletion' && e.status !== 'deleting'
const envLabel = (e: S['Environment']) => `${e.name} · ${t(`environment.kind.${e.kind}`)}`

watch(() => props.project, (v) => { if (v !== undefined && v !== projectId.value) projectId.value = v })
watch(projectId, (v) => { emit('update:project', v); if (!v) emit('update:modelValue', '') })

function projectsLoaded(list: unknown[]) {
  projects.value = list as S['Project'][]
  if (!projectId.value || !projects.value.some((p) => p.id === projectId.value)) projectId.value = projects.value[0]?.id ?? ''
}
function environmentsLoaded(list: unknown[]) {
  environments.value = list as S['Environment'][]
  const keep = environments.value.find((e) => e.id === props.modelValue)
  const pick = keep ?? environments.value.find((e) => e.kind === 'production') ?? environments.value[0]
  emit('update:modelValue', pick?.id ?? '')
}
watch(() => props.modelValue, () => emit('change', { project: projects.value.find((p) => p.id === projectId.value), environment: environments.value.find((e) => e.id === props.modelValue) }))

const showProject = computed(() => !props.compact || projects.value.length !== 1)
const showEnvironment = computed(() => !props.compact || environments.value.length > 1)
</script>

<template>
  <div class="form-row">
    <EntityPicker
      v-show="showProject" v-model="projectId" kind="project" required :label="t('envpicker.project')" :subscription-id="subscriptionId" :filter="projectFilter" :empty="t('common.choose')"
      :hint="simple ? t('envpicker.project_hint.simple') : t('envpicker.project_hint')" :help="t('envpicker.project_help')" :example="t('envpicker.project_example')" @loaded="projectsLoaded"
    />
    <EntityPicker
      v-show="showEnvironment" :model-value="modelValue" kind="environment" required :label="t('envpicker.environment')" :project-id="projectId" :filter="envFilter" :label-of="envLabel"
      :hint="simple ? t('envpicker.environment_hint.simple') : t('envpicker.environment_hint')" :help="t('envpicker.environment_help')" :example="t('envpicker.environment_example')"
      @update:model-value="(v) => emit('update:modelValue', v)" @loaded="environmentsLoaded"
    />
  </div>
</template>
