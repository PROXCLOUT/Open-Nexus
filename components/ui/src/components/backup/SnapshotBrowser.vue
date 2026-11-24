<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { File, Folder, Link2, ChevronRight, Loader2 } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { breadcrumbs, joinPath } from '@/utils/backupTargets'
import { formatBytes, formatDate } from '@/utils/format'
import type { S } from '@/api/types'

/** File browser inside a snapshot: breadcrumbs, folders open on click, files and folders can be ticked (multi-select across folders). Only names and metadata. */
const props = defineProps<{ backupId: string; modelValue: string[] }>()
const emit = defineEmits<{ 'update:modelValue': [paths: string[]] }>()
const { t } = useI18n()
const path = ref('/')
const items = ref<S['BackupFileEntry'][]>([])
const loading = ref(false)
const error = ref('')
const total = ref(0)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const res = await unwrap(api.GET('/backups/{backupId}/files', { params: { path: { backupId: props.backupId }, query: query({ path: path.value, perPage: 200, sort: 'name' }) } }))
    items.value = res.items
    total.value = res.total
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
watch([path, () => props.backupId], load, { immediate: true })

const full = (e: S['BackupFileEntry']) => joinPath(path.value, e.name)
const checked = (e: S['BackupFileEntry']) => props.modelValue.includes(full(e))
function toggle(e: S['BackupFileEntry']) {
  const p = full(e)
  emit('update:modelValue', checked(e) ? props.modelValue.filter((x) => x !== p) : [...props.modelValue, p])
}
const icon = (e: S['BackupFileEntry']) => (e.type === 'dir' ? Folder : e.type === 'symlink' ? Link2 : File)
</script>

<template>
  <div class="browser">
    <nav :aria-label="t('backuptargets.crumbs')" class="crumbs">
      <ol>
        <li v-for="(c, i) in breadcrumbs(path)" :key="c.path">
          <ChevronRight v-if="i > 0" :size="12" aria-hidden="true" />
          <button type="button" :aria-current="c.path === path ? 'page' : undefined" @click="path = c.path">{{ c.label === '/' ? t('backuptargets.root') : c.label }}</button>
        </li>
      </ol>
    </nav>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <p v-else-if="loading" class="muted small" role="status"><Loader2 :size="14" class="spin" aria-hidden="true" /> {{ t('common.loading') }}</p>
    <table v-else>
      <caption class="sr-only">{{ t('backuptargets.browser') }}</caption>
      <thead><tr><th scope="col" class="sel"><span class="sr-only">{{ t('backuptargets.select') }}</span></th><th scope="col">{{ t('backuptargets.file_name') }}</th><th scope="col" class="end">{{ t('backuptargets.run_size') }}</th><th scope="col">{{ t('backuptargets.file_modified') }}</th></tr></thead>
      <tbody>
        <tr v-for="e in items" :key="e.name">
          <td class="sel"><input type="checkbox" :checked="checked(e)" :aria-label="t('backuptargets.select_item', { name: e.name })" @change="toggle(e)" /></td>
          <td>
            <button v-if="e.type === 'dir'" type="button" class="dir" @click="path = full(e)"><component :is="icon(e)" :size="15" aria-hidden="true" /> {{ e.name }}</button>
            <span v-else class="file"><component :is="icon(e)" :size="15" aria-hidden="true" /> {{ e.name }}</span>
          </td>
          <td class="end">{{ e.type === 'file' ? formatBytes(e.sizeBytes) : '' }}</td>
          <td>{{ formatDate(e.modifiedAt, 'short') }}</td>
        </tr>
        <tr v-if="!items.length"><td colspan="4" class="muted">{{ t('backuptargets.folder_empty') }}</td></tr>
      </tbody>
    </table>
    <p class="small muted">{{ t('backuptargets.selected_count', { n: modelValue.length }) }}</p>
  </div>
</template>

<style scoped>
.browser { display: grid; gap: var(--sp-2); max-height: 22rem; overflow: auto; }
.crumbs ol { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: var(--sp-1); align-items: center; }
.crumbs li { display: inline-flex; align-items: center; gap: var(--sp-1); }
.crumbs button, .dir { background: none; border: 0; color: var(--accent); cursor: pointer; padding: 0; font: inherit; display: inline-flex; gap: var(--sp-1); align-items: center; }
.crumbs button[aria-current] { color: var(--text); font-weight: 600; }
table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
th, td { text-align: left; padding: var(--sp-1) var(--sp-2); border-bottom: 1px solid var(--border); }
.end { text-align: right; }
.sel { width: 2rem; }
.file { display: inline-flex; gap: var(--sp-1); align-items: center; }
</style>
