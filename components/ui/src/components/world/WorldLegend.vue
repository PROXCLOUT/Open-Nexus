<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDown, ChevronUp } from 'lucide-vue-next'
import { STATUSES, STATUS_GLYPH, TYPES, shapeOf } from './meta'

const { t } = useI18n()
const open = ref(typeof window === 'undefined' || (window.innerWidth >= 1280 && window.innerHeight >= 820))
</script>

<template>
  <section class="legend" :aria-label="t('world.legend.title')">
    <button type="button" class="head" :aria-expanded="open" @click="open = !open">
      <span>{{ t('world.legend.title') }}</span>
      <component :is="open ? ChevronDown : ChevronUp" :size="16" aria-hidden="true" />
    </button>
    <div v-if="open" class="body">
      <ul class="types">
        <li v-for="ty in TYPES" :key="ty">
          <svg viewBox="-14 -14 28 28" width="22" height="22" aria-hidden="true">
            <path :d="shapeOf(ty, 9).outline" class="sh" /><path :d="shapeOf(ty, 9).inner" class="in" />
          </svg>
          {{ t(`world.type.${ty}`) }}
        </li>
      </ul>
      <ul class="states">
        <li v-for="s in STATUSES" :key="s" :class="`s-${s}`">
          <svg viewBox="-8 -8 16 16" width="16" height="16" aria-hidden="true"><circle r="6" /><path :d="STATUS_GLYPH[s]" /></svg>
          {{ t(`world.status.${s}`) }}
        </li>
      </ul>
      <p class="note">{{ t('world.legend.flow') }}</p>
    </div>
  </section>
</template>

<style scoped>
.legend { width: 17rem; border: 1px solid var(--w-line-strong); border-radius: 10px; background: var(--w-panel); color: var(--w-text); backdrop-filter: blur(8px); font-size: 0.78rem; }
.head { display: flex; width: 100%; justify-content: space-between; align-items: center; min-height: 2.25rem; padding: 0 0.7rem; background: none; border: 0; color: inherit; font: inherit; font-weight: 600; cursor: pointer; border-radius: 10px; }
.head:focus-visible { outline: 2px solid var(--w-focus); outline-offset: -2px; }
.body { padding: 0 0.7rem 0.6rem; }
ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 0.2rem; }
.types { grid-template-columns: 1fr 1fr; margin-bottom: 0.5rem; }
li { display: flex; align-items: center; gap: 0.4rem; color: var(--w-text-2); }
.sh { fill: var(--w-node); stroke: var(--w-accent); stroke-width: 1.6; stroke-linejoin: round; }
.in { fill: none; stroke: var(--w-accent); stroke-width: 1.2; stroke-linecap: round; }
.states svg circle { fill: var(--w-node-strong); stroke: var(--c); stroke-width: 1.4; }
.states svg path { fill: none; stroke: var(--c); stroke-width: 1.5; stroke-linecap: round; stroke-linejoin: round; }
.s-ok { --c: var(--w-ok); } .s-warning { --c: var(--w-warn); } .s-critical { --c: var(--w-crit); } .s-unknown { --c: var(--w-unknown); }
.note { margin: 0.5rem 0 0; color: var(--w-text-2); line-height: 1.35; }
</style>
