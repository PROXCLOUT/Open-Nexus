<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronRight } from 'lucide-vue-next'

/** Inline "Was ist das?" disclosure: a real button toggling a region (keyboard and screen reader friendly, no hover-only tooltip). */
defineProps<{ text: string }>()
const { t } = useI18n()
const open = ref(false)
const id = useId()
</script>

<template>
  <div class="hd">
    <button type="button" class="what" :aria-expanded="open" :aria-controls="id" @click="open = !open">
      <ChevronRight :size="14" aria-hidden="true" class="chev" />{{ t('field.what_is_this') }}
    </button>
    <div v-if="open" :id="id" class="body" role="region" :aria-label="t('field.what_is_this')">{{ text }}</div>
  </div>
</template>

<style scoped>
.hd { display: grid; gap: var(--sp-1); justify-items: start; }
.what { all: unset; cursor: pointer; display: inline-flex; align-items: center; gap: 2px; min-height: 1.5rem; font-size: var(--fs-s); font-weight: 600; color: var(--accent); border-radius: var(--radius-s); }
.what:hover { text-decoration: underline; }
.what:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.chev { transition: transform var(--ease); }
.what[aria-expanded="true"] .chev { transform: rotate(90deg); }
.body { font-size: var(--fs-s); color: var(--text); background: var(--accent-soft); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); max-width: 42rem; white-space: pre-line; }
</style>
