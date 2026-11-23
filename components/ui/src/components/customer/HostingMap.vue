<script setup lang="ts">
import type { Component } from 'vue'
import { Check, TriangleAlert, Info } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

/** "Ihr Hosting auf einen Blick": four clickable nodes (Website, Domain, Sicherung, Schutz). State = colour + icon + words. */
export interface MapNode { id: string; icon: Component; title: string; text: string; tone: 'ok' | 'warn' | 'danger' | 'info'; to: string }
defineProps<{ nodes: MapNode[] }>()
const { t } = useI18n()
const mark = { ok: Check, warn: TriangleAlert, danger: TriangleAlert, info: Info } as const
</script>

<template>
  <ul class="plain map" :aria-label="t('cust.section.map')">
    <li v-for="n in nodes" :key="n.id">
      <RouterLink :to="n.to" class="node" :class="`t-${n.tone}`">
        <span class="ic" aria-hidden="true"><component :is="n.icon" :size="26" /></span>
        <strong>{{ n.title }}</strong>
        <span class="st"><component :is="mark[n.tone]" :size="14" aria-hidden="true" /> {{ n.text }}</span>
      </RouterLink>
    </li>
  </ul>
</template>

<style scoped>
.map { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: var(--sp-3); position: relative; }
@media (min-width: 900px) { .map { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: var(--sp-5); } .map li:not(:last-child)::after { content: ''; position: absolute; width: var(--sp-5); height: 3px; background: var(--border-strong); top: 3.2rem; right: calc(-1 * var(--sp-5)); } }
.map li { position: relative; display: grid; }
.node { --tone: var(--info); display: grid; justify-items: center; text-align: center; gap: var(--sp-1); padding: var(--sp-4) var(--sp-2); min-height: 9rem; border-radius: var(--radius-l); border: 2px solid color-mix(in srgb, var(--tone) 45%, var(--border)); background: var(--surface); color: var(--text); text-decoration: none; align-content: start; }
.node:hover { background: color-mix(in srgb, var(--tone) 8%, var(--surface)); }
.t-ok { --tone: var(--ok); } .t-warn { --tone: var(--warn); } .t-danger { --tone: var(--danger); }
.ic { display: grid; place-items: center; width: 3.25rem; height: 3.25rem; border-radius: 50%; color: var(--tone); background: color-mix(in srgb, var(--tone) 14%, var(--surface)); }
.st { display: inline-flex; align-items: center; justify-content: center; gap: 0.3rem; font-size: var(--fs-s); font-weight: 600; color: var(--tone); }
</style>
