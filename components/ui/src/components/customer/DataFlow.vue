<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AiLocation } from '@/api/types'

/** Tiny data-flow graphic: your text goes to this server and either stays there (local) or travels on to a named provider (external).
 *  Pure SVG with a text alternative; the travelling dot stops under prefers-reduced-motion. */
const props = defineProps<{ location: AiLocation; provider?: string }>()
const { t } = useI18n()
const external = computed(() => props.location === 'external')
const provider = computed(() => props.provider ?? t('ai.location.external_unknown'))
const alt = computed(() => (external.value ? t('cust.ai.flow_external_alt', { provider: provider.value }) : t('cust.ai.flow_local_alt')))
</script>

<template>
  <figure class="flow" :class="{ ext: external }">
    <svg :viewBox="external ? '0 0 360 96' : '0 0 240 96'" role="img" :aria-label="alt" focusable="false">
      <!-- you -->
      <rect x="4" y="26" width="64" height="44" rx="10" class="box you" />
      <text x="36" y="53" text-anchor="middle" class="lbl">{{ t('cust.ai.flow_you') }}</text>
      <!-- line you -> server -->
      <line x1="68" y1="48" :x2="external ? 128 : 168" y2="48" class="line" />
      <!-- server -->
      <rect :x="external ? 128 : 168" y="26" width="64" height="44" rx="10" class="box srv" />
      <text :x="external ? 160 : 200" y="53" text-anchor="middle" class="lbl">{{ t('cust.ai.flow_server') }}</text>
      <template v-if="external">
        <line x1="192" y1="48" x2="252" y2="48" class="line warn" stroke-dasharray="5 4" />
        <path d="M262 62h70a16 16 0 0 0 2-31 22 22 0 0 0-42-6 18 18 0 0 0-30 12 14 14 0 0 0 0 25Z" class="box cloud" />
        <text x="298" y="52" text-anchor="middle" class="lbl">{{ provider.length > 11 ? provider.slice(0, 10) + '…' : provider }}</text>
        <circle r="4" class="dot warn"><animateMotion dur="3s" repeatCount="indefinite" path="M68 48H252" /></circle>
      </template>
      <template v-else>
        <circle r="4" class="dot ok"><animateMotion dur="2s" repeatCount="indefinite" path="M68 48H168" /></circle>
      </template>
    </svg>
    <figcaption>{{ external ? t('cust.ai.flow_external', { provider }) : t('cust.ai.flow_local') }}</figcaption>
  </figure>
</template>

<style scoped>
.flow { margin: 0; display: grid; gap: var(--sp-1); justify-items: start; }
svg { width: min(100%, 22rem); height: auto; }
.box { fill: var(--surface-2); stroke: var(--border-strong); stroke-width: 2; }
.srv { fill: color-mix(in srgb, var(--ok) 14%, var(--surface)); stroke: var(--ok); }
.ext .srv { fill: var(--surface-2); stroke: var(--border-strong); }
.cloud { fill: color-mix(in srgb, var(--warn) 16%, var(--surface)); stroke: var(--warn); }
.lbl { fill: var(--text); font-size: 12px; font-weight: 600; font-family: var(--font); }
.line { stroke: var(--ok); stroke-width: 3; }
.line.warn { stroke: var(--warn); }
.dot.ok { fill: var(--ok); } .dot.warn { fill: var(--warn); }
figcaption { font-weight: 600; font-size: var(--fs-s); color: var(--text); }
@media (prefers-reduced-motion: reduce) { .dot { display: none; } }
</style>
