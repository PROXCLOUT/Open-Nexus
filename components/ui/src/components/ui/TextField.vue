<script setup lang="ts">
import Field from './Field.vue'

defineProps<{
  label: string; modelValue: string | number | null | undefined; type?: string; hint?: string; help?: string; example?: string; error?: string; required?: boolean
  placeholder?: string; multiline?: boolean; rows?: number; autocomplete?: string; mono?: boolean; disabled?: boolean; min?: number; max?: number
}>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const onInput = (e: Event) => emit('update:modelValue', (e.target as HTMLInputElement | HTMLTextAreaElement).value)
</script>

<template>
  <Field v-slot="{ id, describedby, invalid }" :label="label" :hint="hint" :help="help" :example="example" :error="error" :required="required">
    <textarea
      v-if="multiline" :id="id" class="control" :class="{ mono }" :value="modelValue ?? ''" :rows="rows ?? 4" :placeholder="placeholder" :required="required"
      :disabled="disabled" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onInput"
    />
    <input
      v-else :id="id" class="control" :class="{ mono }" :type="type ?? 'text'" :value="modelValue ?? ''" :placeholder="placeholder" :required="required" :autocomplete="autocomplete"
      :disabled="disabled" :min="min" :max="max" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onInput"
    />
  </Field>
</template>
