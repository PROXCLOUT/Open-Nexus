<script setup lang="ts">
import { onMounted, useId, useTemplateRef } from 'vue'

defineProps<{ title: string }>()
const emit = defineEmits<{ close: [] }>()
const el = useTemplateRef<HTMLDialogElement>('el')
const titleId = useId()

// Native modal <dialog>: focus trap, Esc, inert background and focus restore come for free.
onMounted(() => el.value?.showModal())
</script>

<template>
  <dialog ref="el" :aria-labelledby="titleId" @close="emit('close')" @click.self="emit('close')">
    <h2 :id="titleId">{{ title }}</h2>
    <slot />
    <div v-if="$slots.footer" class="footer row"><slot name="footer" /></div>
  </dialog>
</template>

<style scoped>
dialog { border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: var(--text); width: min(34rem, calc(100vw - 2rem)); padding: 1.25rem; }
dialog::backdrop { background: rgb(0 0 0 / .5); }
.footer { justify-content: flex-end; margin-top: 1.25rem; }
</style>
