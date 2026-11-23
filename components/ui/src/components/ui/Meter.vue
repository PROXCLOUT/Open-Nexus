<script setup lang="ts">
import { computed } from 'vue'

/** Usage meter: fill carries severity (accent, warning from 75 %, danger from 90 %); the track is a lighter step of the accent ramp. */
const props = defineProps<{ value: number; max: number | null | undefined; label: string; text?: string }>()

const ratio = computed(() => (props.max && props.max > 0 ? Math.min(1, props.value / props.max) : 0))
const unlimited = computed(() => !props.max)
const level = computed(() => (ratio.value >= 0.9 ? 'danger' : ratio.value >= 0.75 ? 'warn' : 'ok'))
</script>

<template>
  <div class="meter">
    <div class="top">
      <span class="lbl">{{ label }}</span>
      <span class="val tabular">{{ text ?? `${value} / ${max ?? '∞'}` }}</span>
    </div>
    <div class="track" role="meter" :aria-label="label" :aria-valuemin="0" :aria-valuemax="max ?? undefined" :aria-valuenow="value" :aria-valuetext="text">
      <div v-if="!unlimited" class="fill" :class="`l-${level}`" :style="{ width: `${Math.max(ratio * 100, value > 0 ? 2 : 0)}%` }" />
    </div>
  </div>
</template>

<style scoped>
.meter { display: grid; gap: 0.3rem; min-width: 0; }
.top { display: flex; justify-content: space-between; gap: var(--sp-2); font-size: var(--fs-s); }
.lbl { color: var(--text-2); }
.val { color: var(--text); font-weight: 600; }
.track { height: 6px; border-radius: 999px; background: var(--viz-track); overflow: hidden; }
.fill { height: 100%; border-radius: 999px; background: var(--series-1); transition: width 0.3s ease; }
.l-warn { background: var(--viz-warn); }
.l-danger { background: var(--viz-danger); }
</style>
