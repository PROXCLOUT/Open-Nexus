<script setup lang="ts">
import OverflowMenu from '@/components/ui/OverflowMenu.vue'

/**
 * Unified page header: title, status, ONE primary action (default slot) and, in `more`, everything else behind the overflow menu.
 * Pages with a single action need no menu; with several, only the primary one stays visible.
 */
defineProps<{ title: string; subtitle?: string }>()
</script>

<template>
  <header class="page-title">
    <div class="lead">
      <div class="row"><h1>{{ title }}</h1><slot name="status" /></div>
      <p v-if="subtitle" class="sub">{{ subtitle }}</p>
      <slot name="meta" />
    </div>
    <div class="actions">
      <slot />
      <OverflowMenu v-if="$slots.more"><slot name="more" /></OverflowMenu>
    </div>
  </header>
</template>
