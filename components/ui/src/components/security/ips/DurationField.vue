<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import TextField from '@/components/ui/TextField.vue'
import { formatDuration, parseDuration } from './ipsFormat'

/** Duration input in words ("10 Minuten", "2 h"); emits seconds, or `null` while the text is not understood or out of range. */
const props = defineProps<{ label: string; modelValue: number | null; min: number; max: number; hint?: string; help?: string; example?: string; required?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [seconds: number | null] }>()
const { t } = useI18n()
const text = ref(props.modelValue == null ? '' : formatDuration(props.modelValue))
const seconds = computed(() => parseDuration(text.value))
const error = computed(() => {
  if (!text.value.trim()) return props.required ? t('secips.duration.required') : ''
  if (seconds.value === null) return t('secips.duration.invalid')
  if (seconds.value < props.min || seconds.value > props.max) return t('secips.duration.range', { min: formatDuration(props.min), max: formatDuration(props.max) })
  return ''
})
const preview = computed(() => (seconds.value !== null && !error.value ? t('secips.duration.means', { value: formatDuration(seconds.value) }) : props.hint))
watch([seconds, error], () => emit('update:modelValue', error.value || seconds.value === null ? null : seconds.value))
</script>

<template>
  <TextField v-model="text" :label="label" :hint="preview" :help="help" :example="example" :error="error" :required="required" :placeholder="example" autocomplete="off" />
</template>
