<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Check, Copy } from 'lucide-vue-next'
import type { FileEntry } from '@/views/files/filePath'
import { fileKind } from '@/views/files/filePath'
import { modeToSymbolic, totalSize } from '@/views/files/fileUi'
import { formatBytes, formatDate } from '@/utils/format'
import { useToasts } from '@/composables/useToasts'
import Drawer from '@/components/ui/Drawer.vue'
import FileIcon from './FileIcon.vue'

/** Properties of the selected entries (or of the current folder when nothing is selected). */
const props = defineProps<{ entries: FileEntry[]; paths: string[]; folderPath: string; folderLabel: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { push } = useToasts()
const copied = ref(false)

const one = computed(() => (props.entries.length === 1 ? props.entries[0] : null))
const path = computed(() => (one.value ? props.paths[0] : props.folderPath))
const title = computed(() => one.value?.name ?? (props.entries.length > 1 ? t('files.selected', { count: props.entries.length }) : props.folderLabel))

async function copyPath() {
  try {
    await navigator.clipboard.writeText(path.value)
    copied.value = true
    push(t('files.path_copied'))
    setTimeout(() => { copied.value = false }, 1800)
  } catch { push(t('files.copy_failed'), 'danger') }
}
</script>

<template>
  <Drawer :title="t('files.properties')" side="right" @close="emit('close')">
    <div class="pp">
      <div class="hd">
        <FileIcon :entry="one ?? { name: '', type: 'dir' }" :size="36" />
        <strong class="nm">{{ title }}</strong>
      </div>
      <dl v-if="one">
        <dt>{{ t('files.prop_type') }}</dt><dd>{{ one.type === 'dir' ? t('files.kind_folder') : one.type === 'symlink' ? t('files.kind_link') : t(`files.kind_${fileKind(one)}`) }}</dd>
        <dt>{{ t('files.col_size') }}</dt><dd>{{ one.type === 'dir' ? t('files.size_unknown') : `${formatBytes(one.size)} (${one.size.toLocaleString()} B)` }}</dd>
        <dt>{{ t('files.col_modified') }}</dt><dd>{{ formatDate(one.mtime) }}</dd>
        <dt>{{ t('files.col_mode') }}</dt><dd><code>{{ modeToSymbolic(one.mode, one.type) }}</code> <span class="muted">{{ one.mode }}</span></dd>
        <dt>{{ t('files.col_owner') }}</dt><dd>{{ one.owner }}</dd>
        <template v-if="one.linkTarget"><dt>{{ t('files.prop_target') }}</dt><dd><code>{{ one.linkTarget }}</code></dd></template>
      </dl>
      <dl v-else-if="entries.length > 1">
        <dt>{{ t('files.prop_count') }}</dt><dd>{{ entries.length }}</dd>
        <dt>{{ t('files.col_size') }}</dt><dd>{{ formatBytes(totalSize(entries)) }}<span v-if="entries.some((e) => e.type === 'dir')" class="muted"> ({{ t('files.size_without_folders') }})</span></dd>
      </dl>
      <p v-else class="muted">{{ t('files.prop_folder_hint') }}</p>
      <div class="path">
        <span class="lbl">{{ t('files.prop_path') }}</span>
        <div class="prow"><code class="p">{{ path }}</code>
          <button type="button" class="cp" :aria-label="t('files.copy_path')" :title="t('files.copy_path')" @click="copyPath"><Check v-if="copied" :size="16" aria-hidden="true" /><Copy v-else :size="16" aria-hidden="true" /></button>
        </div>
      </div>
    </div>
  </Drawer>
</template>

<style scoped>
.pp { padding: var(--sp-4); display: grid; gap: var(--sp-4); }
.hd { display: flex; align-items: center; gap: var(--sp-3); }
.nm { overflow-wrap: anywhere; }
dl { display: grid; grid-template-columns: auto 1fr; gap: var(--sp-2) var(--sp-4); margin: 0; font-size: var(--fs); }
dt { color: var(--text-2); }
dd { margin: 0; overflow-wrap: anywhere; }
.path .lbl { display: block; color: var(--text-2); margin-bottom: var(--sp-1); }
.prow { display: flex; gap: var(--sp-2); align-items: flex-start; padding: var(--sp-2) var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface-2); }
.p { flex: 1; overflow-wrap: anywhere; font-size: var(--fs-s); }
.cp { all: unset; cursor: pointer; display: grid; place-items: center; width: 1.9rem; height: 1.9rem; border-radius: var(--radius-s); color: var(--text-2); }
.cp:hover { background: var(--surface-3); color: var(--text); }
.cp:focus-visible { outline: 2px solid var(--focus); }
</style>
