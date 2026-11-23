<script setup lang="ts">
import { onMounted, useId, useTemplateRef } from 'vue'
import { X } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

withDefaults(defineProps<{ title: string; side?: 'left' | 'right' }>(), { side: 'left' })
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const el = useTemplateRef<HTMLDialogElement>('el')
const titleId = useId()

onMounted(() => el.value?.showModal())
</script>

<template>
  <dialog ref="el" :class="`side-${side}`" :aria-labelledby="titleId" @close="emit('close')" @click.self="emit('close')">
    <header class="head">
      <h2 :id="titleId">{{ title }}</h2>
      <button type="button" class="x" :aria-label="t('common.close')" @click="emit('close')"><X :size="18" aria-hidden="true" /></button>
    </header>
    <div class="body"><slot /></div>
  </dialog>
</template>

<style scoped>
dialog { margin: 0; height: 100dvh; max-height: 100dvh; width: min(22rem, 90vw); border: 0; padding: 0; background: var(--glass); backdrop-filter: var(--glass-blur); color: var(--text); box-shadow: var(--shadow-2); }
dialog[open] { display: flex; flex-direction: column; animation: slide 0.18s ease-out; }
.side-left { margin-right: auto; }
.side-right { margin-left: auto; }
dialog::backdrop { background: var(--scrim); }
.head { display: flex; justify-content: space-between; align-items: center; padding: var(--sp-3) var(--sp-4); border-bottom: 1px solid var(--border); }
.x { display: grid; place-items: center; width: var(--touch); height: var(--touch); border: 0; background: transparent; border-radius: var(--radius); cursor: pointer; color: var(--text-2); }
.body { overflow: auto; flex: 1; }
@keyframes slide { from { transform: translateX(var(--from, -1.5rem)); opacity: 0; } to { transform: none; opacity: 1; } }
.side-right { --from: 1.5rem; }
</style>
