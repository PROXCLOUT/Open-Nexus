<script setup lang="ts">
import { RouterLink } from 'vue-router'

withDefaults(defineProps<{
  variant?: 'primary' | 'secondary' | 'danger' | 'ghost'
  to?: string
  href?: string
  type?: 'button' | 'submit'
  busy?: boolean
  disabled?: boolean
}>(), { variant: 'secondary', type: 'button' })
</script>

<template>
  <RouterLink v-if="to" :to="to" class="btn" :class="variant"><slot /></RouterLink>
  <a v-else-if="href" :href="href" class="btn" :class="variant" target="_blank" rel="noopener noreferrer"><slot /></a>
  <button v-else :type="type" class="btn" :class="variant" :disabled="disabled || busy" :aria-busy="busy">
    <span v-if="busy" class="spinner" aria-hidden="true" />
    <slot />
  </button>
</template>
