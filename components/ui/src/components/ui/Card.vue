<script setup lang="ts">
defineProps<{ title?: string; flush?: boolean; tone?: 'danger' }>()
</script>

<template>
  <section class="card" :class="[{ flush }, tone && `t-${tone}`]">
    <header v-if="title || $slots.actions" class="head">
      <h2 v-if="title">{{ title }}</h2>
      <div v-if="$slots.actions" class="actions"><slot name="actions" /></div>
    </header>
    <div class="body"><slot /></div>
  </section>
</template>

<style scoped>
.card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--hl), var(--shadow-1); min-width: 0; overflow: clip; }
.t-danger { border-color: color-mix(in srgb, var(--danger) 55%, var(--border)); }
.head { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); padding: var(--sp-4) var(--sp-5) 0; flex-wrap: wrap; }
.head h2 { font-size: var(--fs); letter-spacing: -0.005em; }
.actions { display: flex; gap: var(--sp-2); }
.body { padding: var(--sp-4) var(--sp-5) var(--sp-5); }
.flush .body { padding: 0; }
.flush .head { padding-bottom: var(--sp-3); }
@media (max-width: 480px) { .head, .body { padding-inline: var(--sp-4); } }
</style>
