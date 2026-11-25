<script setup lang="ts">
import { onMounted, ref, useTemplateRef } from 'vue'
import { splitExt } from '@/views/files/fileUi'

/** Inline name editor (rename, new file/folder): Enter or leaving the field confirms, Esc cancels. */
const props = defineProps<{ initial: string; label: string; error?: string; selectBase?: boolean; allowSame?: boolean }>()
const emit = defineEmits<{ commit: [value: string]; cancel: [] }>()
const value = ref(props.initial)
const input = useTemplateRef<HTMLInputElement>('input')
let done = false

onMounted(() => {
  const el = input.value
  if (!el) return
  el.focus()
  // Renaming selects the name without its extension, like an explorer does.
  el.setSelectionRange(0, props.selectBase ? splitExt(props.initial)[0].length : props.initial.length)
})
function commit() {
  if (done) return
  const v = value.value.trim()
  if (!v || (v === props.initial && !props.allowSame)) { done = true; emit('cancel'); return }
  done = true
  emit('commit', v)
}
function cancel() { if (!done) { done = true; emit('cancel') } }
</script>

<template>
  <span class="edit">
    <input ref="input" v-model="value" class="ed" :class="{ bad: !!error }" type="text" autocomplete="off" spellcheck="false" :aria-label="label" :aria-invalid="!!error || undefined" @keydown.enter.prevent.stop="commit" @keydown.esc.prevent.stop="cancel" @keydown.stop @blur="commit" @click.stop @dblclick.stop />
    <span v-if="error" class="msg" role="alert">{{ error }}</span>
  </span>
</template>

<style scoped>
.edit { display: inline-flex; flex-direction: column; min-width: 0; max-width: 100%; }
.ed { font: inherit; color: var(--text); background: var(--surface); border: 1px solid var(--accent); border-radius: var(--radius-s); padding: 0.15rem 0.4rem; min-width: 9rem; max-width: 100%; box-shadow: var(--glow); }
.ed:focus-visible { outline: 2px solid var(--focus); outline-offset: 1px; }
.ed.bad { border-color: var(--danger); }
.msg { color: var(--danger); font-size: var(--fs-xs); }
</style>
