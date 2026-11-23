<script setup lang="ts">
import { useToasts } from '@/composables/useToasts'

const { toasts } = useToasts()
</script>

<template>
  <div class="toasts" role="status" aria-live="polite">
    <p v-for="toast in toasts" :key="toast.id" class="toast" :class="`tone-${toast.tone}`">{{ toast.message }}</p>
  </div>
</template>

<style scoped>
.toasts { position: fixed; bottom: 1rem; left: 1rem; right: 1rem; display: grid; gap: .5rem; justify-items: center; pointer-events: none; z-index: 50; }
.toast { margin: 0; background: var(--surface); border: 2px solid var(--tone); border-radius: var(--radius); padding: .6rem 1rem; max-width: 32rem; box-shadow: 0 8px 24px rgb(0 0 0 / .25); }
</style>
