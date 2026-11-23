<script setup lang="ts">
import { computed } from 'vue'

/** Tiny trend line: 2px stroke, ~10 % area wash, end dot with a surface ring. Always carries an accessible summary. */
const props = withDefaults(defineProps<{ points: number[]; label: string; width?: number; height?: number }>(), { width: 96, height: 28 })

const geometry = computed(() => {
  const pts = props.points
  if (pts.length < 2) return null
  const pad = 4
  const min = Math.min(...pts)
  const max = Math.max(...pts)
  const span = max - min || 1
  const xs = (i: number) => pad + (i * (props.width - pad * 2)) / (pts.length - 1)
  const ys = (v: number) => props.height - pad - ((v - min) / span) * (props.height - pad * 2)
  const coords = pts.map((v, i) => [xs(i), ys(v)] as const)
  const line = coords.map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`).join(' ')
  const last = coords[coords.length - 1]
  const area = `${line} L${last[0].toFixed(1)} ${props.height} L${coords[0][0].toFixed(1)} ${props.height} Z`
  return { line, area, last }
})
</script>

<template>
  <svg v-if="geometry" class="spark" :viewBox="`0 0 ${width} ${height}`" :width="width" :height="height" role="img" :aria-label="label">
    <path :d="geometry.area" class="area" />
    <path :d="geometry.line" class="line" />
    <circle :cx="geometry.last[0]" :cy="geometry.last[1]" r="4" class="dot" />
  </svg>
</template>

<style scoped>
.spark { display: block; max-width: 100%; overflow: visible; }
.line { fill: none; stroke: var(--series-1); stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.area { fill: var(--series-1); opacity: 0.1; }
.dot { fill: var(--series-1); stroke: var(--surface); stroke-width: 2; }
</style>
