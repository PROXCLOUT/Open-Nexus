<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import { exportFileName, saveFile } from './storeBundle'

/** Export of a template as a bundle file: the draft (default) or the published version. */
const props = defineProps<{ id: string; name: string; headVersion: string; publishedVersion: string | null }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const which = ref<'head' | 'published'>('head')
const busy = ref(false)
const error = ref('')

async function run() {
  busy.value = true
  error.value = ''
  try {
    const res = await api.GET('/system/store/items/{storeItemId}/export', { params: { path: { storeItemId: props.id }, query: { version: which.value } }, parseAs: 'text' })
    if (res.error !== undefined || !res.response.ok) throw Object.assign(new Error('export'), { problem: res.error })
    const version = which.value === 'published' ? props.publishedVersion : props.headVersion
    saveFile(exportFileName(props.id, version ?? props.headVersion), res.data as string)
    push(t('storeadmin.export.done', { name: props.name }))
    emit('close')
  } catch (e) { error.value = e instanceof Error && e.message === 'export' ? t('storeadmin.export.failed') : errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('storeadmin.export.title', { name })" :submit-label="t('storeadmin.export.submit')" :busy="busy" :error="error" @close="emit('close')" @submit="run">
    <p class="muted small">{{ t('storeadmin.export.intro') }}</p>
    <fieldset class="choice">
      <legend>{{ t('storeadmin.export.which') }}</legend>
      <label><input v-model="which" type="radio" value="head" data-test="export-head" /> {{ t('storeadmin.export.head', { version: headVersion }) }}</label>
      <label><input v-model="which" type="radio" value="published" :disabled="!publishedVersion" data-test="export-published" /> {{ publishedVersion ? t('storeadmin.export.published', { version: publishedVersion }) : t('storeadmin.export.not_published') }}</label>
    </fieldset>
  </FormDialog>
</template>

<style scoped>
.choice { display: grid; gap: var(--sp-2); border: 0; padding: 0; margin: 0; }
.choice legend { font-weight: 600; margin-bottom: var(--sp-1); }
</style>
