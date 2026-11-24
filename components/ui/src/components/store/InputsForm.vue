<script setup lang="ts">
import { watch } from 'vue'
import { useI18n } from 'vue-i18n'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { InputField } from './storeAdmin'

/**
 * The form a customer (or an operator in the test run) fills in for the inputs of a Store entry. Defaults are preset; `password`
 * fields are write-only secrets. `model` maps the input key to its value (booleans stay booleans).
 */
const props = defineProps<{ fields: InputField[] }>()
const model = defineModel<Record<string, string | boolean>>({ required: true })
const { t } = useI18n()

watch(() => props.fields, (fields) => {
  for (const f of fields) {
    if (model.value[f.key] === undefined && f.default !== null && f.default !== undefined) model.value[f.key] = f.type === 'bool' ? f.default === true || f.default === 'true' : String(f.default)
  }
}, { immediate: true })

const text = (k: string) => (model.value[k] == null ? '' : String(model.value[k]))
const set = (k: string, v: string | boolean) => { model.value = { ...model.value, [k]: v } }
</script>

<template>
  <div class="stack">
    <template v-for="f in fields" :key="f.key">
      <Switch v-if="f.type === 'bool'" :model-value="model[f.key] === true" :label="f.label" :hint="f.hint ?? undefined" :help="f.help ?? undefined" :example="f.example ?? undefined" @update:model-value="set(f.key, $event)" />
      <SelectField
        v-else-if="f.type === 'select'" :model-value="text(f.key)" :label="f.label" :required="f.required" :options="(f.options ?? []).map((o) => ({ value: o, label: o }))"
        :empty="t('common.choose')" :hint="f.hint ?? undefined" :help="f.help ?? undefined" :example="f.example ?? undefined" @update:model-value="set(f.key, $event)"
      />
      <TextField
        v-else :model-value="text(f.key)" :type="f.type === 'password' ? 'password' : f.type === 'number' ? 'number' : 'text'" :autocomplete="f.type === 'password' ? 'new-password' : 'off'"
        :label="f.label" :required="f.required" :hint="f.hint ?? (f.type === 'password' ? t('storeadmin.install.password_hint') : undefined)" :help="f.help ?? undefined" :example="f.example ?? undefined"
        @update:model-value="set(f.key, $event)"
      />
    </template>
  </div>
</template>
