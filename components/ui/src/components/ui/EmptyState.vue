<script setup lang="ts">
import type { Component } from 'vue'

defineProps<{ icon?: Component; title: string; text?: string }>()
</script>

<template>
  <div class="empty">
    <component :is="icon" v-if="icon" :size="32" class="ic" aria-hidden="true" />
    <h3>{{ title }}</h3>
    <p v-if="text" class="muted">{{ text }}</p>
    <div v-if="$slots.default" class="act"><slot /></div>
  </div>
</template>

<style scoped>
.empty { display: grid; justify-items: center; text-align: center; gap: var(--sp-2); padding: var(--sp-7) var(--sp-4); }
.empty h3 { font-size: var(--fs-l); }
.empty p { max-width: 34rem; margin: 0; }
.ic { color: var(--text-3); }
.act { margin-top: var(--sp-3); display: flex; gap: var(--sp-2); flex-wrap: wrap; justify-content: center; }
</style>
