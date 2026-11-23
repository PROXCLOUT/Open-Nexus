<script setup lang="ts">
defineProps<{ tone: 'ok' | 'warn' | 'danger' | 'info'; title: string }>()
</script>

<template>
  <article class="card state" :class="`tone-${tone}`">
    <h2 class="state-title"><span class="state-icon" aria-hidden="true" />{{ title }}</h2>
    <p v-if="$slots.default" class="muted"><slot /></p>
    <div v-if="$slots.action" class="state-action"><slot name="action" /></div>
  </article>
</template>

<style scoped>
.state { border-left: 6px solid var(--tone); display: grid; gap: .5rem; }
.state-title { display: flex; gap: .6rem; align-items: center; margin: 0; }
.state-icon { flex: none; width: .9em; height: .9em; border-radius: 50%; background: var(--tone); }
.tone-warn .state-icon { border-radius: 2px; }
.tone-danger .state-icon { border-radius: 0; clip-path: polygon(50% 0, 100% 100%, 0 100%); }
.state p { margin: 0; }
.state-action { margin-top: .25rem; }
</style>
