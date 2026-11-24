<script setup lang="ts">
import { computed } from 'vue'
import qrcode from 'qrcode-generator'
import { qrInput } from '@/utils/mail'

/** QR code as inline SVG (no image request, no external service). Dark modules on a light plate with a quiet zone, so it scans in dark mode too. */
const props = withDefaults(defineProps<{ value: string | null | undefined; label: string; size?: number }>(), { size: 176 })

const QUIET = 4
const model = computed(() => {
  const text = qrInput(props.value)
  if (text === null) return null
  try {
    const qr = qrcode(0, 'M')
    qr.addData(text)
    qr.make()
    const n = qr.getModuleCount()
    // one path per horizontal run of dark modules keeps the SVG small
    let d = ''
    for (let y = 0; y < n; y++) {
      let x = 0
      while (x < n) {
        if (!qr.isDark(y, x)) { x++; continue }
        const start = x
        while (x < n && qr.isDark(y, x)) x++
        d += `M${start + QUIET} ${y + QUIET}h${x - start}v1h-${x - start}z`
      }
    }
    return { d, box: n + QUIET * 2 }
  } catch {
    return null
  }
})
</script>

<template>
  <svg v-if="model" class="qr" :viewBox="`0 0 ${model.box} ${model.box}`" :width="size" :height="size" role="img" :aria-label="label" shape-rendering="crispEdges">
    <rect :width="model.box" :height="model.box" fill="#ffffff" />
    <path :d="model.d" fill="#000000" />
  </svg>
</template>

<style scoped>
.qr { display: block; max-width: 100%; height: auto; border-radius: var(--radius); border: 1px solid var(--border); }
</style>
