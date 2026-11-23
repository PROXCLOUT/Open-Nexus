<script setup lang="ts">
/** Monospace text block. Content is always rendered as text (never as HTML): logs and AI output are data. */
defineProps<{ text: string; label: string; maxHeight?: string }>()
</script>

<template>
  <pre class="code" tabindex="0" :aria-label="label" :style="{ maxHeight }"><code>{{ text }}</code></pre>
</template>

<style scoped>
.code { margin: 0; padding: var(--sp-3) var(--sp-4); background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius); overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 0.8125rem; line-height: 1.55; }
</style>
