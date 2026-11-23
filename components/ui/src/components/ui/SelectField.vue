<script setup lang="ts">
import Field from './Field.vue'

export interface Option { value: string; label: string }
defineProps<{ label: string; modelValue: string | null | undefined; options: Option[]; hint?: string; help?: string; example?: string; error?: string; required?: boolean; disabled?: boolean; empty?: string }>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
</script>

<template>
  <Field v-slot="{ id, describedby, invalid }" :label="label" :hint="hint" :help="help" :example="example" :error="error" :required="required">
    <select
      :id="id" class="control" :value="modelValue ?? ''" :required="required" :disabled="disabled" :aria-describedby="describedby" :aria-invalid="invalid || undefined"
      @change="emit('update:modelValue', ($event.target as HTMLSelectElement).value)"
    >
      <option v-if="empty !== undefined" value="">{{ empty }}</option>
      <option v-for="o in options" :key="o.value" :value="o.value">{{ o.label }}</option>
    </select>
  </Field>
</template>
