<script setup lang="ts">
import type { Component } from 'vue'

/** One state, one sentence, at most one primary action (default slot). The tone is always paired with an icon and the sentence. */
withDefaults(defineProps<{ icon: Component; title: string; text?: string; tone?: 'ok' | 'warn' | 'danger' | 'info' }>(), { tone: 'info' })
</script>

<template>
  <article class="state" :class="`t-${tone}`">
    <span class="ic" aria-hidden="true"><component :is="icon" :size="24" /></span>
    <div class="txt">
      <h3>{{ title }}</h3>
      <p v-if="text">{{ text }}</p>
      <slot name="extra" />
    </div>
    <div v-if="$slots.default" class="act"><slot /></div>
  </article>
</template>

<style scoped>
.state { --tone: var(--info); display: grid; grid-template-columns: auto minmax(0, 1fr); gap: var(--sp-2) var(--sp-4); align-items: start; padding: var(--sp-5); background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-1); }
.t-ok { --tone: var(--ok); } .t-warn { --tone: var(--warn); } .t-danger { --tone: var(--danger); }
.ic { display: grid; place-items: center; width: 3rem; height: 3rem; border-radius: 50%; color: var(--tone); background: color-mix(in srgb, var(--tone) 14%, var(--surface)); }
h3 { font-size: var(--fs-l); line-height: 1.3; margin-top: 0.1rem; }
p { margin: 0.2rem 0 0; color: var(--text-2); }
.act { grid-column: 1 / -1; display: flex; }
@media (min-width: 600px) { .act { grid-column: 2; } }
@media (max-width: 599px) { .act > :deep(*) { flex: 1; } .state { padding: var(--sp-4); } }
</style>
