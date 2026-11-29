<script setup lang="ts">
import { computed } from 'vue'
import Field from './Field.vue'

const props = defineProps<{
  label: string; modelValue: string | number | null | undefined; type?: string; hint?: string; help?: string; example?: string; error?: string; required?: boolean
  placeholder?: string; multiline?: boolean; rows?: number; autocomplete?: string; mono?: boolean; disabled?: boolean; min?: number; max?: number
}>()
/** UX audit 2026-11-29: the example of a text field lives in the placeholder (no permanent "Beispiel:" line); "Was ist das?" stays. */
const shownPlaceholder = computed(() => props.placeholder ?? props.example)
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const onInput = (e: Event) => emit('update:modelValue', (e.target as HTMLInputElement | HTMLTextAreaElement).value)
</script>

<template>
  <Field v-slot="{ id, describedby, invalid }" :label="label" :hint="hint" :help="help" :example="placeholder ? example : undefined" :error="error" :required="required">
    <textarea
      v-if="multiline" :id="id" class="control" :class="{ mono }" :value="modelValue ?? ''" :rows="rows ?? 4" :placeholder="shownPlaceholder" :required="required"
      :disabled="disabled" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onInput"
    />
    <input
      v-else :id="id" class="control" :class="{ mono }" :type="type ?? 'text'" :value="modelValue ?? ''" :placeholder="shownPlaceholder" :required="required" :autocomplete="autocomplete"
      :disabled="disabled" :min="min" :max="max" :aria-describedby="describedby" :aria-invalid="invalid || undefined" @input="onInput"
    />
  </Field>
</template>
