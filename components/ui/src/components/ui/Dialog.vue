<script setup lang="ts">
import { onMounted, useId, useTemplateRef } from 'vue'
import { X } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

withDefaults(defineProps<{ title: string; size?: 's' | 'm' | 'l'; dismissible?: boolean }>(), { size: 'm', dismissible: true })
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const el = useTemplateRef<HTMLDialogElement>('el')
const titleId = useId()

// Native modal <dialog>: focus trap, Esc, inert background and focus restore come for free.
onMounted(() => el.value?.showModal())
</script>

<template>
  <dialog ref="el" :class="`size-${size}`" :aria-labelledby="titleId" @close="emit('close')" @cancel="(e) => { if (!dismissible) e.preventDefault() }" @click.self="dismissible && emit('close')">
    <header class="head">
      <h2 :id="titleId">{{ title }}</h2>
      <button v-if="dismissible" type="button" class="x" :aria-label="t('common.close')" @click="emit('close')"><X :size="18" aria-hidden="true" /></button>
    </header>
    <div class="body"><slot /></div>
    <footer v-if="$slots.footer" class="foot"><slot name="footer" /></footer>
  </dialog>
</template>

<style scoped>
dialog { text-align: left; border: 1px solid var(--border); border-radius: var(--radius-l); background: var(--surface); color: var(--text); padding: 0; box-shadow: var(--shadow-2);
  width: min(var(--w, 32rem), calc(100vw - 1.5rem)); max-height: calc(100dvh - 2rem); overflow: hidden; }
dialog[open] { display: flex; flex-direction: column; }
dialog::backdrop { background: var(--scrim); }
.size-s { --w: 26rem; } .size-l { --w: 46rem; }
.head { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); padding: var(--sp-4) var(--sp-5); border-bottom: 1px solid var(--border); }
.x { display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border: 0; background: transparent; border-radius: var(--radius); cursor: pointer; color: var(--text-2); }
.x:hover { background: var(--surface-2); }
.body { padding: var(--sp-5); overflow: auto; display: grid; gap: var(--sp-3); align-content: start; }
.foot { display: flex; justify-content: flex-end; gap: var(--sp-2); flex-wrap: wrap; padding: var(--sp-3) var(--sp-5); border-top: 1px solid var(--border); background: var(--surface-2); }
</style>
