<script setup lang="ts">
withDefaults(defineProps<{ lines?: number; height?: string }>(), { lines: 1, height: '1rem' })
</script>

<template>
  <div class="sk" aria-hidden="true">
    <span v-for="n in lines" :key="n" class="bar" :style="{ height, width: n === lines && lines > 1 ? '60%' : '100%' }" />
  </div>
</template>

<style scoped>
.sk { display: grid; gap: var(--sp-2); }
.bar { display: block; border-radius: var(--radius-s); background: linear-gradient(90deg, var(--surface-2), var(--surface-3), var(--surface-2)); background-size: 200% 100%; animation: shimmer 1.4s ease-in-out infinite; }
@keyframes shimmer { from { background-position: 200% 0; } to { background-position: -200% 0; } }
@media (prefers-reduced-motion: reduce) { .bar { animation: none; } }
</style>
