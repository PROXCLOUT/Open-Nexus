<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap } from '@/composables/useApi'
import SelectField from '@/components/ui/SelectField.vue'
import InputsForm from './InputsForm.vue'
import type { InputField } from './storeAdmin'
import type { S } from '@/api/types'

/**
 * Extra install fields of an entry written by the operator (trust `local`): the environment whose cell runs the install script and the inputs
 * the entry asks for. Passwords are write-only. Nothing runs before the plan is confirmed.
 */
const props = defineProps<{ projectId: string; fields: InputField[]; hasScripts: boolean }>()
const environmentId = defineModel<string>('environmentId', { required: true })
const values = defineModel<Record<string, string | boolean>>('values', { required: true })
const { t } = useI18n()

const environments = ref<S['Environment'][]>([])
watch(() => props.projectId, async (id) => {
  environments.value = []
  environmentId.value = ''
  if (!id) return
  const res = await unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: id } } })).catch(() => null)
  environments.value = (res?.items ?? []).filter((e) => e.status === 'active')
  environmentId.value = (environments.value.find((e) => e.kind === 'production') ?? environments.value[0])?.id ?? ''
}, { immediate: true })
</script>

<template>
  <div class="stack">
    <p v-if="hasScripts" class="muted small">{{ t('storeadmin.install.scripts_note') }}</p>
    <SelectField
      v-model="environmentId" :required="hasScripts" :label="t('storeadmin.install.environment')" :empty="t('common.choose')"
      :options="environments.map((e) => ({ value: e.id, label: `${e.name} · ${t(`environment.kind.${e.kind}`)}` }))"
      :hint="t('storeadmin.install.environment_hint')" :help="t('storeadmin.install.environment_help')" :example="t('environment.kind.production')"
    />
    <InputsForm v-if="fields.length" v-model="values" :fields="fields" />
  </div>
</template>
