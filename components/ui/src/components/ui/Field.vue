<script setup lang="ts">
import { useId } from 'vue'

/** Label + hint + error around any control; the control gets `id` and `describedby` from the slot scope. */
defineProps<{ label: string; hint?: string; error?: string; required?: boolean }>()
const id = useId()
</script>

<template>
  <div class="field">
    <label :for="id">{{ label }}<span v-if="required" class="req" aria-hidden="true"> *</span></label>
    <slot :id="id" :describedby="`${id}-d`" :invalid="!!error" />
    <p :id="`${id}-d`" class="d" :class="{ err: !!error }" :role="error ? 'alert' : undefined">{{ error || hint }}</p>
  </div>
</template>

<style scoped>
.field { display: grid; gap: 0.3rem; align-content: start; min-width: 0; }
label { font-weight: 600; font-size: var(--fs); }
.req { color: var(--danger); }
.d { margin: 0; font-size: var(--fs-s); color: var(--text-2); }
.d:empty { display: none; }
.d.err { color: var(--danger); font-weight: 600; }
</style>
