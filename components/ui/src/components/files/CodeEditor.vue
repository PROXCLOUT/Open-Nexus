<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Skeleton from '@/components/ui/Skeleton.vue'
import type { LangId } from '@/views/files/filePath'
import type { EditorHandle } from './codemirror'

/** CodeMirror 6 in a lazy chunk. `modelValue` is the text; `docKey` changes when another file is loaded (resets the view). */
const props = defineProps<{ modelValue: string; lang: LangId; readonly?: boolean; docKey: string }>()
const emit = defineEmits<{ 'update:modelValue': [text: string]; save: [] }>()
const { t } = useI18n()
const host = ref<HTMLElement | null>(null)
const failed = ref(false)
const ready = ref(false)
let handle: EditorHandle | null = null

onMounted(async () => {
  try {
    const cm = await import('./codemirror')
    if (!host.value) return
    const phrases: Record<string, string> = {}
    for (const k of ['Find', 'Replace', 'next', 'previous', 'all', 'match case', 'regexp', 'by word', 'replace', 'replace all', 'close', 'Go to line', 'go', 'Folded lines', 'Unfolded lines', 'to', 'folded code', 'unfold', 'Fold line', 'Unfold line']) {
      const key = `files.cm.${k.toLowerCase().replace(/\s+/g, '_')}`
      phrases[k] = t(key)
    }
    handle = await cm.createEditor({
      parent: host.value, doc: props.modelValue, lang: props.lang, readOnly: !!props.readonly, phrases,
      onChange: (text) => emit('update:modelValue', text),
      onSave: () => emit('save'),
    })
    ready.value = true
  } catch { failed.value = true }
})

watch(() => props.docKey, () => { handle?.setText(props.modelValue); void handle?.setLanguage(props.lang) })
// External change of the text (reload after a conflict, restore): write it into the editor unless it is the same text.
watch(() => props.modelValue, (v) => { if (handle && v !== handle.getText()) handle.setText(v) })
watch(() => props.lang, (l) => { void handle?.setLanguage(l) })
watch(() => props.readonly, (r) => handle?.setReadOnly(!!r))
onBeforeUnmount(() => handle?.destroy())

defineExpose({ openSearch: () => handle?.openSearch(), focus: () => handle?.focus() })
</script>

<template>
  <div class="ed">
    <Skeleton v-if="!ready && !failed" :lines="8" />
    <p v-if="failed" class="err" role="alert">{{ t('files.editor_failed') }}</p>
    <div ref="host" class="host" :aria-label="t('files.editor_label')" />
  </div>
</template>

<style scoped>
.ed { min-height: 0; display: grid; }
.host { min-height: 0; height: 100%; }
.host :deep(.cm-editor) { height: 100%; }
</style>
