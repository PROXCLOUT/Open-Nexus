<script setup lang="ts">
import type { Component } from 'vue'
import { Sparkles } from 'lucide-vue-next'

/** Empty state that teaches: a small icon composition, one sentence, one action (default slot). */
defineProps<{ icon: Component; title: string; text?: string; accent?: Component }>()
</script>

<template>
  <div class="empty">
    <div class="art" aria-hidden="true">
      <span class="sat s1"><component :is="accent ?? Sparkles" :size="16" /></span>
      <span class="main"><component :is="icon" :size="38" /></span>
      <span class="sat s2" />
    </div>
    <h3>{{ title }}</h3>
    <p v-if="text">{{ text }}</p>
    <div v-if="$slots.default" class="act"><slot /></div>
  </div>
</template>

<style scoped>
.empty { display: grid; justify-items: center; text-align: center; gap: var(--sp-2); padding: var(--sp-6) var(--sp-4); background: var(--surface); border: 1px dashed var(--border-strong); border-radius: var(--radius-l); }
.art { position: relative; width: 7.5rem; height: 6rem; margin-bottom: var(--sp-2); }
.main { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); width: 5.5rem; height: 5.5rem; border-radius: 42% 58% 55% 45% / 50% 45% 55% 50%; display: grid; place-items: center; color: var(--accent); background: var(--accent-soft); }
.sat { position: absolute; border-radius: 50%; display: grid; place-items: center; }
.s1 { top: 0; right: 0.3rem; width: 2rem; height: 2rem; background: color-mix(in srgb, var(--warn) 18%, var(--surface)); color: var(--warn); }
.s2 { bottom: 0.2rem; left: 0.4rem; width: 1rem; height: 1rem; background: color-mix(in srgb, var(--ok) 28%, var(--surface)); }
h3 { font-size: var(--fs-l); }
p { margin: 0; max-width: 30rem; color: var(--text-2); }
.act { margin-top: var(--sp-3); display: flex; gap: var(--sp-2); flex-wrap: wrap; justify-content: center; }
</style>
