<script setup lang="ts">
import { computed, ref, watchEffect } from 'vue'
import { useI18n } from 'vue-i18n'
import { Folder, FolderUp } from 'lucide-vue-next'
import { errorMessage } from '@/composables/useApi'
import { filesApi, type FileScope } from '@/views/files/filesApi'
import { breadcrumbs, joinPath, parentPath, sortEntries, type FileEntry } from '@/views/files/filePath'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Skeleton from '@/components/ui/Skeleton.vue'

/** Folder picker for move/copy: browse folders, choose "this folder". Paths in `exclude` (the things being moved) are not offered. */
const props = defineProps<{ scope: FileScope; title: string; confirmLabel: string; start: string; exclude?: string[] }>()
const emit = defineEmits<{ close: []; pick: [path: string] }>()
const { t } = useI18n()
const path = ref(props.start)
const entries = ref<FileEntry[]>([])
const loading = ref(true)
const error = ref('')

watchEffect(async () => {
  const p = path.value
  loading.value = true
  error.value = ''
  try {
    const l = await filesApi.list(props.scope, p)
    entries.value = sortEntries(l.entries.filter((e) => e.type === 'dir'), 'name', 'asc')
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
})

const excluded = (name: string) => (props.exclude ?? []).includes(joinPath(path.value, name))
const crumbs = computed(() => breadcrumbs(path.value))
/** Moving a folder into itself or below is refused: the current folder must not be one of the sources or inside one. */
const insideSource = computed(() => (props.exclude ?? []).some((x) => path.value === x || path.value.startsWith(`${x}/`)))
</script>

<template>
  <Dialog :title="title" size="m" @close="emit('close')">
    <nav class="crumbs" :aria-label="t('files.path')">
      <template v-for="(c, i) in crumbs" :key="c.path">
        <button type="button" class="crumb" :aria-current="i === crumbs.length - 1 ? 'location' : undefined" @click="path = c.path">{{ c.root ? t('files.root') : c.name }}</button>
        <span v-if="i < crumbs.length - 1" class="sep" aria-hidden="true">{{ '/' }}</span>
      </template>
    </nav>
    <Skeleton v-if="loading" :lines="4" />
    <p v-else-if="error" class="err" role="alert">{{ error }}</p>
    <ul v-else class="list">
      <li v-if="path !== '/'"><button type="button" class="row" @click="path = parentPath(path)"><FolderUp :size="16" aria-hidden="true" />{{ t('files.up') }}</button></li>
      <li v-for="e in entries" :key="e.name">
        <button type="button" class="row" :disabled="excluded(e.name)" @click="path = joinPath(path, e.name)"><Folder :size="16" aria-hidden="true" />{{ e.name }}</button>
      </li>
      <li v-if="entries.length === 0" class="muted empty">{{ t('files.no_subfolders') }}</li>
    </ul>
    <p v-if="insideSource" class="err" role="alert">{{ t('files.target_inside_source') }}</p>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button variant="primary" :disabled="insideSource || loading" @click="emit('pick', path)">{{ t('files.pick_here', { path }) }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.crumbs { display: flex; flex-wrap: wrap; align-items: center; gap: 2px; }
.crumb { all: unset; cursor: pointer; padding: 0.15rem 0.4rem; border-radius: var(--radius-s); color: var(--accent); }
.crumb:hover { background: var(--accent-soft); }
.crumb:focus-visible { outline: 2px solid var(--focus); }
.crumb[aria-current] { color: var(--text); font-weight: 600; }
.sep { color: var(--text-3); }
.list { list-style: none; margin: 0; padding: 0; border: 1px solid var(--border); border-radius: var(--radius); max-height: 18rem; overflow: auto; }
.row { all: unset; box-sizing: border-box; width: 100%; display: flex; align-items: center; gap: var(--sp-2); padding: 0.55rem var(--sp-3); cursor: pointer; min-height: var(--touch); }
.row:hover:not(:disabled) { background: var(--surface-2); }
.row:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; }
.row:disabled { opacity: 0.45; cursor: not-allowed; }
.list li + li { border-top: 1px solid var(--border); }
.empty { padding: var(--sp-3); }
</style>
