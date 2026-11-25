<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlignLeft, Map as MapIcon, Replace, Search, WrapText } from 'lucide-vue-next'
import Skeleton from '@/components/ui/Skeleton.vue'
import { LANGUAGES, canFormat, detectLanguage } from './languages'
import { loadMonaco } from './loader'
import { createEditorSession, type EditorSession } from './session'

/**
 * Monaco (the VS Code engine) in a lazy chunk. `modelValue` is the text; `docKey` changes when another file is loaded.
 * The language comes from `language` or, if absent, from `fileName`; the status bar lets the user pick another one.
 */
const props = defineProps<{ modelValue: string; fileName?: string; language?: string; readonly?: boolean; docKey: string }>()
const emit = defineEmits<{ 'update:modelValue': [text: string]; save: [] }>()
const { t, locale } = useI18n()
const host = ref<HTMLElement | null>(null)
const failed = ref(false)
const ready = ref(false)
let session: EditorSession | null = null
let stopTheme: (() => void) | null = null

const detected = computed(() => props.language ?? (props.fileName ? detectLanguage(props.fileName) : 'plaintext'))
const lang = ref(detected.value)
const pos = ref({ line: 1, column: 1, selected: 0 })
const eol = ref<'LF' | 'CRLF'>('LF')
const minimap = ref(false)
const wrap = ref(false)
const canFmt = computed(() => canFormat(lang.value) && !props.readonly)

onMounted(async () => {
  try {
    const m = await loadMonaco(locale.value)
    if (!host.value) return
    const monaco = m.monaco
    m.applyTheme()
    session = createEditorSession(monaco, {
      parent: host.value, value: props.modelValue, language: lang.value, readOnly: !!props.readonly, theme: m.THEME,
      minimap: minimap.value, wordWrap: wrap.value,
      onChange: (text) => emit('update:modelValue', text),
      onSave: () => emit('save'),
      onCursor: (p) => { pos.value = p },
      onEol: (e) => { eol.value = e },
    })
    // Follow the panel theme (data-theme attribute and the system preference)
    const retheme = () => { m.applyTheme(); session?.setTheme(m.THEME) }
    const mo = new MutationObserver(retheme)
    mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
    const mq = window.matchMedia('(prefers-color-scheme: dark)')
    mq.addEventListener('change', retheme)
    stopTheme = () => { mo.disconnect(); mq.removeEventListener('change', retheme) }
    ready.value = true
  } catch { failed.value = true }
})

watch(() => props.docKey, () => {
  lang.value = detected.value
  session?.setText(props.modelValue)
  session?.setLanguage(lang.value)
})
// External change of the text (reload after a conflict, restore): write it into the editor unless it is the same text.
watch(() => props.modelValue, (v) => { if (session && v !== session.getText()) session.setText(v) })
watch(detected, (l) => { lang.value = l; session?.setLanguage(l) })
watch(() => props.readonly, (r) => session?.setReadOnly(!!r))
onBeforeUnmount(() => { stopTheme?.(); session?.destroy(); session = null })

function pick(e: Event) { lang.value = (e.target as HTMLSelectElement).value; session?.setLanguage(lang.value) }
function pickEol(e: Event) { eol.value = (e.target as HTMLSelectElement).value as 'LF' | 'CRLF'; session?.setEol(eol.value) }
function toggleMinimap() { minimap.value = !minimap.value; session?.setMinimap(minimap.value) }
function toggleWrap() { wrap.value = !wrap.value; session?.setWordWrap(wrap.value) }

defineExpose({
  openSearch: () => void session?.run('actions.find'),
  openReplace: () => void session?.run('editor.action.startFindReplace'),
  format: () => session?.run('editor.action.formatDocument'),
  focus: () => session?.focus(),
})
</script>

<template>
  <div class="ed">
    <div class="stage">
      <div ref="host" class="host" :aria-label="t('files.editor_label')" />
      <Skeleton v-if="!ready && !failed" class="skel" :lines="8" :aria-label="t('editor.loading')" />
    </div>
    <p v-if="failed" class="err" role="alert">{{ t('files.editor_failed') }}</p>
    <div v-if="ready" class="status" role="toolbar" :aria-label="t('editor.status')">
      <button type="button" class="b" :title="t('editor.find')" :aria-label="t('editor.find')" @click="session?.run('actions.find')"><Search :size="14" aria-hidden="true" /></button>
      <button v-if="!readonly" type="button" class="b" :title="t('editor.replace')" :aria-label="t('editor.replace')" @click="session?.run('editor.action.startFindReplace')"><Replace :size="14" aria-hidden="true" /></button>
      <button v-if="canFmt" type="button" class="b" :title="t('editor.format')" :aria-label="t('editor.format')" @click="session?.run('editor.action.formatDocument')"><AlignLeft :size="14" aria-hidden="true" /></button>
      <button type="button" class="b" :class="{ on: wrap }" :aria-pressed="wrap" :title="t('editor.wrap')" :aria-label="t('editor.wrap')" @click="toggleWrap"><WrapText :size="14" aria-hidden="true" /></button>
      <button type="button" class="b" :class="{ on: minimap }" :aria-pressed="minimap" :title="t('editor.minimap')" :aria-label="t('editor.minimap')" @click="toggleMinimap"><MapIcon :size="14" aria-hidden="true" /></button>
      <span v-if="readonly" class="ro">{{ t('editor.readonly') }}</span>
      <span class="grow" />
      <span class="pos">{{ t('editor.position', { line: pos.line, col: pos.column }) }}<template v-if="pos.selected"> · {{ t('editor.selected', { n: pos.selected }) }}</template></span>
      <select class="sel" :value="lang" :aria-label="t('editor.language')" @change="pick">
        <option v-for="l in LANGUAGES" :key="l.id" :value="l.id">{{ l.label }}</option>
      </select>
      <select class="sel" :value="eol" :disabled="readonly" :aria-label="t('editor.eol')" @change="pickEol">
        <option value="LF">{{ "LF" }}</option>
        <option value="CRLF">{{ "CRLF" }}</option>
      </select>
      <span class="enc" :title="t('editor.encoding')">{{ "UTF-8" }}</span>
    </div>
  </div>
</template>

<style scoped>
.ed { min-height: 0; display: grid; grid-template-rows: minmax(0, 1fr) auto; background: var(--surface); }
.stage { position: relative; min-height: 0; }
.host { position: absolute; inset: 0; }
.skel { position: absolute; inset: 0; padding: var(--sp-3); background: var(--surface); }
.err { margin: var(--sp-3); }
.status { display: flex; align-items: center; gap: var(--sp-2); flex-wrap: wrap; padding: 0.2rem var(--sp-2); background: var(--surface-2); border-top: 1px solid var(--border); font-size: var(--fs-xs); color: var(--text-2); }
.grow { flex: 1; }
.b { display: inline-grid; place-items: center; min-width: 1.75rem; height: 1.75rem; background: transparent; color: var(--text-2); border: 1px solid transparent; border-radius: var(--radius-s); cursor: pointer; }
.b:hover { background: var(--surface-3); color: var(--text); }
.b.on { background: var(--accent-soft); color: var(--accent); border-color: var(--accent); }
.b:focus-visible, .sel:focus-visible { outline: 2px solid var(--accent); outline-offset: 1px; }
.sel { font: inherit; color: var(--text); background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius-s); padding: 0.1rem 0.3rem; }
.ro { padding: 0 var(--sp-2); }
.pos, .enc { white-space: nowrap; }
</style>
