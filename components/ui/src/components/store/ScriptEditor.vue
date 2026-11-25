<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import CodeEditor from '@/components/editor/CodeEditor.vue'
import Meter from '@/components/ui/Meter.vue'
import { MAX_SCRIPT_KB } from './storeAdmin'

/** One shell script (POSIX sh, at most 64 KiB) in the shared code editor (Monaco). `docKey` resets the view when another phase or version is shown. */
const props = defineProps<{ modelValue: string; docKey: string; label: string; readonly?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [text: string] }>()
const { t } = useI18n()
const bytes = computed(() => new TextEncoder().encode(props.modelValue).length)
</script>

<template>
  <div class="script">
    <Meter :value="bytes" :max="MAX_SCRIPT_KB * 1024" :label="t('storeadmin.scripts.size_label')" :text="t('storeadmin.scripts.size', { kb: (bytes / 1024).toFixed(1), max: MAX_SCRIPT_KB })" class="meter" />
    <div class="ed" role="group" :aria-label="label">
      <CodeEditor :model-value="modelValue" language="shell" :readonly="readonly" :doc-key="docKey" @update:model-value="emit('update:modelValue', $event)" />
    </div>
  </div>
</template>

<style scoped>
.script { display: grid; gap: var(--sp-2); }
.meter { max-width: 22rem; }
.ed { border: 1px solid var(--border-strong); border-radius: var(--radius); overflow: hidden; height: min(60vh, 28rem); min-height: 12rem; display: grid; }
</style>
