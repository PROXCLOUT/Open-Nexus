<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import TextField from './TextField.vue'

/** Edits a JSON object as text; only valid JSON is written back to the model, errors are shown inline. */
const props = defineProps<{ modelValue: unknown; label: string; hint?: string; help?: string; example?: string; rows?: number }>()
const emit = defineEmits<{ 'update:modelValue': [value: unknown] }>()
const { t } = useI18n()

const stringify = (v: unknown) => (v === undefined || v === null ? '' : JSON.stringify(v, null, 2))
const text = ref(stringify(props.modelValue))
const error = ref('')

watch(() => props.modelValue, (v) => {
  // Keep the user's formatting while the parsed value is unchanged
  try { if (JSON.stringify(JSON.parse(text.value || 'null')) === JSON.stringify(v ?? null)) return } catch { /* invalid draft: replace */ }
  text.value = stringify(v)
})

function onInput(v: string) {
  text.value = v
  if (!v.trim()) { error.value = ''; emit('update:modelValue', undefined); return }
  try { emit('update:modelValue', JSON.parse(v)); error.value = '' } catch { error.value = t('common.invalid_json') }
}
</script>

<template>
  <TextField :model-value="text" :label="label" :hint="hint" :help="help" :example="example" :error="error" multiline mono :rows="rows ?? 4" @update:model-value="onInput" />
</template>
