<script setup lang="ts">
import { computed } from 'vue'
import { fileIconKey } from '@/views/files/fileUi'
import type { FileEntry } from '@/views/files/filePath'
import { FILE_ICONS } from './fileIcons'

/** Icon of a file or folder by type and extension; the family also sets the (calm) tint. */
const props = withDefaults(defineProps<{ entry: Pick<FileEntry, 'name' | 'type'>; size?: number }>(), { size: 18 })
const key = computed(() => fileIconKey(props.entry))
</script>

<template>
  <component :is="FILE_ICONS[key]" :size="size" aria-hidden="true" class="fi" :class="`k-${key}`" />
</template>

<style scoped>
.fi { flex: none; color: var(--text-2); }
.k-folder { color: var(--accent); }
.k-image, .k-video, .k-audio { color: var(--series-3); }
.k-archive { color: var(--warn); }
.k-code, .k-web, .k-shell, .k-json { color: var(--series-1); }
.k-key { color: var(--danger); }
</style>
