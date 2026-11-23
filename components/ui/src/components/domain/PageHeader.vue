<script setup lang="ts">
defineProps<{ title: string; subtitle?: string }>()
</script>

<template>
  <header class="page-title">
    <div class="lead">
      <div class="row"><h1>{{ title }}</h1><slot name="status" /></div>
      <p v-if="subtitle" class="sub">{{ subtitle }}</p>
      <slot name="meta" />
    </div>
    <div class="actions"><slot /></div>
  </header>
</template>
