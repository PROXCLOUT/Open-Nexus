<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Folder, FolderOpen, ArrowUp } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import TextField from '@/components/ui/TextField.vue'
import Button from '@/components/ui/Button.vue'
import Dialog from '@/components/ui/Dialog.vue'
import { childRoot, documentRootErrorKey, filesPathOf, normalizeDocumentRoot, parentRoot } from '../documentRoot'

/**
 * Start directory of a website: text field with validation and examples; with `environmentId` also a folder picker
 * (the folders below `www`, from the files API). `modelValue` is what the user typed; `normalizeDocumentRoot` gives the value to send.
 */
const props = defineProps<{ modelValue: string; environmentId?: string; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [value: string] }>()
const { t } = useI18n()

const problem = computed(() => {
  const r = normalizeDocumentRoot(props.modelValue)
  return r.ok ? '' : t(documentRootErrorKey(r.problem))
})

const open = ref(false)
const browsing = ref('.')
const folders = ref<string[]>([])
const loading = ref(false)
const failure = ref('')
const browsingPath = computed(() => 'www' + (browsing.value === '.' ? '' : '/' + browsing.value))

async function load(root: string) {
  loading.value = true
  failure.value = ''
  try {
    const listing = await unwrap(api.GET('/environments/{environmentId}/files', { params: { path: { environmentId: props.environmentId! }, query: { path: filesPathOf(root) } } }))
    folders.value = listing.entries.filter((e) => e.type === 'dir').map((e) => e.name).sort((a, b) => a.localeCompare(b))
    browsing.value = root
  } catch (e) {
    failure.value = errorMessage(e)
    folders.value = []
  } finally { loading.value = false }
}
function show() {
  const r = normalizeDocumentRoot(props.modelValue)
  open.value = true
  void load(r.ok ? r.value : '.')
}
function choose() {
  emit('update:modelValue', browsing.value)
  open.value = false
}
</script>

<template>
  <div class="docroot">
    <div class="row">
      <div class="grow">
        <TextField
          :model-value="modelValue" :label="t('services.wizard.document_root')" :hint="t('services.wizard.document_root_hint')" :help="t('services.wizard.document_root_help')"
          :example="t('services.document_root.example')" :error="problem" :disabled="disabled" mono @update:model-value="(v) => emit('update:modelValue', v)"
        />
      </div>
      <Button v-if="environmentId" :icon="FolderOpen" :disabled="disabled" class="pick" @click="show">{{ t('services.document_root.pick') }}</Button>
    </div>

    <Dialog v-if="open" :title="t('services.document_root.pick_title')" @close="open = false">
      <p class="small muted">{{ t('services.document_root.pick_hint') }}</p>
      <p class="path mono" aria-live="polite">{{ browsingPath }}</p>
      <p v-if="failure" class="err" role="alert">{{ failure }}</p>
      <ul class="list" :aria-busy="loading">
        <li v-if="browsing !== '.'"><button type="button" class="entry" @click="load(parentRoot(browsing))"><ArrowUp :size="16" aria-hidden="true" />{{ t('services.document_root.up') }}</button></li>
        <li v-for="name in folders" :key="name"><button type="button" class="entry" @click="load(childRoot(browsing, name))"><Folder :size="16" aria-hidden="true" />{{ name }}</button></li>
        <li v-if="!loading && !failure && folders.length === 0" class="muted small empty">{{ t('services.document_root.no_folders') }}</li>
      </ul>
      <template #footer>
        <Button @click="open = false">{{ t('common.cancel') }}</Button>
        <Button variant="primary" @click="choose">{{ t('services.document_root.choose', { path: browsingPath }) }}</Button>
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
.docroot { display: grid; gap: var(--sp-2); }
.row { display: flex; gap: var(--sp-3); align-items: flex-end; flex-wrap: wrap; }
.grow { flex: 1 1 14rem; min-width: 0; }
.pick { margin-bottom: 0.1rem; }
.path { margin: 0 0 var(--sp-2); }
.list { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; max-height: 18rem; overflow: auto; }
.entry { display: flex; gap: var(--sp-2); align-items: center; width: 100%; text-align: left; background: none; border: 0; padding: var(--sp-2); border-radius: var(--radius-m); color: inherit; cursor: pointer; font: inherit; }
.entry:hover, .entry:focus-visible { background: var(--surface-2, var(--border)); }
.empty { padding: var(--sp-2); }
.err { color: var(--danger, #b3261e); }
</style>
