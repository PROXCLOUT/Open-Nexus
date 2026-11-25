<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download, ImageOff } from 'lucide-vue-next'
import { errorMessage } from '@/composables/useApi'
import { filesApi, type FileScope } from '@/views/files/filesApi'
import { baseName } from '@/views/files/filePath'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Skeleton from '@/components/ui/Skeleton.vue'

/** Image preview: SVG through the text endpoint, bitmaps through the (one-time) download link. Without a source: download offer. */
const props = defineProps<{ scope: FileScope; path: string }>()
const emit = defineEmits<{ close: []; download: [] }>()
const { t } = useI18n()
const src = ref('')
const loading = ref(true)
const failed = ref('')
let blobUrl = ''

onMounted(async () => {
  try {
    if (/\.svg$/i.test(props.path)) {
      const f = await filesApi.read(props.scope, props.path)
      if (f.content == null) throw new Error('empty')
      blobUrl = URL.createObjectURL(new Blob([f.content], { type: 'image/svg+xml' }))
      src.value = blobUrl
    } else {
      src.value = (await filesApi.download(props.scope, props.path)).url
    }
  } catch (e) { failed.value = errorMessage(e) } finally { loading.value = false }
})
onBeforeUnmount(() => { if (blobUrl) URL.revokeObjectURL(blobUrl) })
</script>

<template>
  <Dialog :title="baseName(path)" size="l" @close="emit('close')">
    <Skeleton v-if="loading" :lines="6" />
    <div v-else-if="src && !failed" class="frame"><img :src="src" :alt="baseName(path)" @error="failed = t('files.preview_failed'); src = ''" /></div>
    <div v-else class="fail" role="status"><ImageOff :size="28" aria-hidden="true" /><p>{{ failed || t('files.preview_failed') }}</p></div>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.close') }}</Button>
      <Button :icon="Download" @click="emit('download')">{{ t('files.download') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.frame { display: grid; place-items: center; min-height: 12rem; padding: var(--sp-3); border-radius: var(--radius); border: 1px solid var(--border);
  background: repeating-conic-gradient(var(--surface-2) 0% 25%, var(--surface) 0% 50%) 0 0 / 18px 18px; }
img { max-width: 100%; max-height: 62dvh; object-fit: contain; }
.fail { display: grid; justify-items: center; gap: var(--sp-2); padding: var(--sp-5); color: var(--text-2); text-align: center; }
</style>
