<script setup lang="ts">
defineProps<{ title: string; hint?: string }>()
</script>

<template>
  <div class="card empty">
    <h2>{{ title }}</h2>
    <p v-if="hint" class="muted">{{ hint }}</p>
    <slot />
  </div>
</template>
