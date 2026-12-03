<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Badge from '@/components/ui/Badge.vue'
import { defaultMode, importBody, normalizeId, parseBundle, suggestId, type Bundle, type ImportMode } from './storeBundle'
import type { S } from '@/api/types'

/** Import of a template bundle: choose file, check it (dry run on the server), decide update or new, import as a draft, open it. */
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const router = useRouter()
const { push } = useToasts()

type Preview = { id: string; name: string; version: string; kind: string; exists: boolean; builtIn: boolean; existingName: string | null; publishedVersion: string | null; newIdFree: boolean | null }
const bundle = ref<Bundle | null>(null)
const preview = ref<Preview | null>(null)
const mode = ref<ImportMode>('new')
const newId = ref('')
const busy = ref(false)
const error = ref('')

const targetId = computed(() => normalizeId(newId.value))
const needsNewId = computed(() => mode.value === 'new' && !!preview.value?.exists)
const canImport = computed(() => !!preview.value && !preview.value.builtIn && (!needsNewId.value || (targetId.value !== '' && targetId.value !== preview.value.id)))

async function chosen(ev: Event) {
  const file = (ev.target as HTMLInputElement).files?.[0]
  bundle.value = preview.value = null
  error.value = ''
  if (!file) return
  const parsed = parseBundle(await file.text(), file.size)
  if (!parsed.ok) { error.value = t(`storeadmin.import.problem.${parsed.problem}`); return }
  busy.value = true
  try {
    const p = (await unwrap(api.POST('/system/store/items/import', { body: importBody(parsed.bundle, 'update', '', true) }))) as unknown as Preview
    bundle.value = parsed.bundle
    preview.value = p
    mode.value = defaultMode(p.exists)
    newId.value = suggestId(p.id)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function run() {
  if (!bundle.value || !canImport.value) return
  busy.value = true
  error.value = ''
  try {
    const id = needsNewId.value ? targetId.value : ''
    const item = (await unwrap(api.POST('/system/store/items/import', { body: importBody(bundle.value, mode.value, id) }))) as S['StoreItemAdminDetail']
    push(t('storeadmin.import.done', { name: item.name }))
    emit('close')
    void router.push(`/system/store-items/${item.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('storeadmin.import.title')" :submit-label="t('storeadmin.import.submit')" :busy="busy" :error="error" :disabled="!canImport" @close="emit('close')" @submit="run">
    <p class="muted small">{{ t('storeadmin.import.intro') }}</p>
    <label class="file">
      <span>{{ t('storeadmin.import.file') }}</span>
      <input type="file" accept=".json,application/json" data-test="import-file" @change="chosen" />
    </label>
    <template v-if="preview">
      <dl class="facts" data-test="import-preview">
        <dt>{{ t('common.name') }}</dt><dd>{{ preview.name }}</dd>
        <dt>{{ t('storeadmin.import.id') }}</dt><dd><code>{{ preview.id }}</code></dd>
        <dt>{{ t('storeadmin.import.kind') }}</dt><dd>{{ preview.kind }}</dd>
        <dt>{{ t('storeadmin.import.bundle_version') }}</dt><dd class="mono">{{ preview.version }}</dd>
      </dl>
      <p v-if="preview.builtIn" class="err" role="alert">{{ t('storeadmin.import.builtin') }}</p>
      <template v-else>
        <Badge :tone="preview.exists ? 'warn' : 'ok'" dot>{{ preview.exists ? t('storeadmin.import.exists', { name: preview.existingName ?? preview.id }) : t('storeadmin.import.free') }}</Badge>
        <fieldset v-if="preview.exists" class="choice">
          <legend>{{ t('storeadmin.import.choose') }}</legend>
          <label><input v-model="mode" type="radio" value="update" /> {{ t('storeadmin.import.update') }}</label>
          <label><input v-model="mode" type="radio" value="new" /> {{ t('storeadmin.import.as_new') }}</label>
        </fieldset>
        <TextField
          v-if="needsNewId" v-model="newId" mono :label="t('storeadmin.import.new_id')" :hint="t('storeadmin.import.new_id_hint')" example="local.mein-werkzeug"
        />
        <p class="small muted">{{ preview.exists && mode === 'update' ? t('storeadmin.import.note_update', { published: preview.publishedVersion ?? '–' }) : t('storeadmin.import.note_new') }}</p>
      </template>
    </template>
  </FormDialog>
</template>

<style scoped>
.file { display: grid; gap: var(--sp-2); }
.facts { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; }
.facts dt { color: var(--text-muted); }
.facts dd { margin: 0; }
.choice { display: grid; gap: var(--sp-2); border: 0; padding: 0; margin: 0; }
.choice legend { font-weight: 600; margin-bottom: var(--sp-1); }
.err { color: var(--danger); }
</style>
