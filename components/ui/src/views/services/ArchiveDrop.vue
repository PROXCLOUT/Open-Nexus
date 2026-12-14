<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { FileArchive, X } from 'lucide-vue-next'
import Button from '@/components/ui/Button.vue'
import { archiveNameValid, formatBytes, UPLOAD_MAX_BYTES } from './uploadForm'

/** Drop zone for one archive (ZIP or tar.gz): drag and drop or the file dialog; the choice is checked by name and size only. */
const file = defineModel<File | null>({ default: null })
const props = defineProps<{ disabled?: boolean }>()
const { t } = useI18n()
const over = ref(false)
const input = ref<HTMLInputElement>()

const error = computed(() => {
  const f = file.value
  if (!f) return ''
  if (!archiveNameValid(f.name)) return t('upload.file_type')
  if (f.size > UPLOAD_MAX_BYTES) return t('upload.file_big', { max: formatBytes(UPLOAD_MAX_BYTES) })
  return ''
})
function pick(files: FileList | null | undefined) {
  if (props.disabled || !files || files.length === 0) return
  file.value = files[0]!
}
function onDrop(e: DragEvent) {
  over.value = false
  pick(e.dataTransfer?.files)
}
</script>

<template>
  <div class="drop" :class="{ over, bad: !!error }" @dragover.prevent="over = !disabled" @dragleave="over = false" @drop.prevent="onDrop">
    <FileArchive :size="28" aria-hidden="true" />
    <template v-if="file">
      <strong class="name">{{ file.name }}</strong>
      <span class="small muted">{{ formatBytes(file.size) }}</span>
      <Button v-if="!disabled" size="s" variant="ghost" :icon="X" @click="file = null; if (input) input.value = ''">{{ t('upload.remove_file') }}</Button>
    </template>
    <template v-else>
      <strong>{{ t('upload.drop') }}</strong>
      <span class="small muted">{{ t('upload.drop_hint', { max: formatBytes(UPLOAD_MAX_BYTES) }) }}</span>
      <Button variant="secondary" :disabled="disabled" @click="input?.click()">{{ t('upload.choose_file') }}</Button>
    </template>
    <input ref="input" type="file" accept=".zip,.tgz,.tar.gz,application/zip,application/gzip" class="sr-only" tabindex="-1" :aria-label="t('upload.choose_file')" @change="pick(($event.target as HTMLInputElement).files)" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.drop { display: grid; justify-items: center; gap: var(--sp-2); padding: var(--sp-5); border: 2px dashed var(--border-strong); border-radius: var(--radius-l); text-align: center; background: var(--surface); }
.drop.over { border-color: var(--accent); background: var(--accent-soft); }
.drop.bad { border-color: var(--danger); }
.name { overflow-wrap: anywhere; }
.err { margin: 0; }
</style>
