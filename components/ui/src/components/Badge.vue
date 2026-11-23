<script setup lang="ts">
defineProps<{ tone?: 'ok' | 'warn' | 'danger' | 'info' | 'neutral' }>()
</script>

<template>
  <span class="badge" :class="tone && `tone-${tone}`"><slot /></span>
</template>
